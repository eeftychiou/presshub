import { WorkerLogger } from '../logger';
import {
  DocumentPortalTarget,
  DownloadedDocumentItem,
  ScanDocumentOptions,
  ScanDocumentResult,
  SeededPortalResult,
  scanDocumentPortals
} from './scanner';

export interface DocumentPortalPlan {
  due: boolean;
  targets: DocumentPortalTarget[];
  known_urls?: string[];
  max_bytes?: number;
}

export type ScanDocumentPortalsFn = (
  targets: DocumentPortalTarget[],
  knownUrls: string[],
  maxBytes: number,
  options?: ScanDocumentOptions
) => Promise<ScanDocumentResult>;

export interface DocumentPortalClientOptions {
  wpUrl: string;
  workerSecret: string;
  fetchFn?: typeof fetch;
  scanFn?: ScanDocumentPortalsFn;
}

export class DocumentPortalClient {
  private readonly wpUrl: string;
  private readonly workerSecret: string;
  private readonly fetchFn: typeof fetch;
  private readonly scanFn: ScanDocumentPortalsFn;
  private running = false;

  constructor(options: DocumentPortalClientOptions) {
    this.wpUrl = options.wpUrl.trim().replace(/\/+$/, '');
    this.workerSecret = options.workerSecret.trim();
    this.fetchFn = options.fetchFn || globalThis.fetch;
    this.scanFn = options.scanFn || scanDocumentPortals;
  }

  private authHeaders(extra: Record<string, string> = {}): Record<string, string> {
    return {
      'X-PressHub-Secret': this.workerSecret,
      Authorization: `Bearer ${this.workerSecret}`,
      ...extra
    };
  }

  private async postIngest(payload: Record<string, any>): Promise<{ ok: boolean; status: number; json?: any }> {
    const resp = await this.fetchFn(
      `${this.wpUrl}/wp-json/presshub-social/v1/documents/ingest`,
      {
        method: 'POST',
        headers: this.authHeaders({ 'Content-Type': 'application/json' }),
        body: JSON.stringify(payload)
      }
    );
    if (!resp.ok) {
      return { ok: false, status: resp.status };
    }
    const json = await resp.json().catch(() => ({}));
    return { ok: true, status: resp.status, json };
  }

  public async runOnce(force = false): Promise<{ ran: boolean; ingested: number; seeded: number }> {
    if (this.running) {
      return { ran: false, ingested: 0, seeded: 0 };
    }
    this.running = true;
    try {
      const qs = force ? '?force=1' : '';
      const planResp = await this.fetchFn(
        `${this.wpUrl}/wp-json/presshub-social/v1/documents/targets${qs}`,
        {
          method: 'GET',
          headers: this.authHeaders()
        }
      );
      if (!planResp.ok) {
        WorkerLogger.warn('Documents', `Targets check failed: HTTP ${planResp.status}`);
        return { ran: false, ingested: 0, seeded: 0 };
      }

      const plan = (await planResp.json()) as DocumentPortalPlan;
      if (!plan.due || !Array.isArray(plan.targets) || plan.targets.length === 0) {
        return { ran: false, ingested: 0, seeded: 0 };
      }

      let totalSeeded = 0;
      let totalUploaded = 0;
      let totalAdded = 0;

      const uploadSeed = async (seed: SeededPortalResult) => {
        if (!seed.urls.length) return;
        try {
          const res = await this.postIngest({
            seed_only: true,
            portal_url: seed.portal_url,
            urls: seed.urls,
            mark_scan_done: false
          });
          if (res.ok) {
            totalSeeded += Number(res.json?.seeded || 0);
          } else {
            WorkerLogger.warn('Documents', `Seed failed for ${seed.portal_url}: HTTP ${res.status}`);
          }
        } catch (err: any) {
          WorkerLogger.warn('Documents', `Seed error for ${seed.portal_url}: ${err.message}`);
        }
      };

      const uploadItem = async (item: DownloadedDocumentItem) => {
        totalUploaded++;
        try {
          const res = await this.postIngest({
            items: [item],
            mark_scan_done: false
          });
          if (res.ok) {
            totalAdded += Number(res.json?.added || 0);
          } else {
            WorkerLogger.warn('Documents', `Ingest failed for ${item.url}: HTTP ${res.status}`);
          }
        } catch (err: any) {
          WorkerLogger.warn('Documents', `Ingest error for ${item.url}: ${err.message}`);
        }
      };

      // Stream one document at a time via onItem/onSeed so Node never holds all
      // downloaded base64 files in memory simultaneously.
      const scanRes = await this.scanFn(
        plan.targets,
        Array.isArray(plan.known_urls) ? plan.known_urls : [],
        typeof plan.max_bytes === 'number' && plan.max_bytes > 0 ? plan.max_bytes : 15728640,
        {
          onSeed: uploadSeed,
          onItem: uploadItem
        }
      );

      for (const seed of scanRes?.seededPortals || []) {
        await uploadSeed(seed);
      }
      for (const item of scanRes?.items || []) {
        await uploadItem(item);
      }

      // Stamp last_scan (and record any permanent worker-side skips) at the end of the cycle.
      const skipUrls = Array.isArray(scanRes?.skippedUrls) ? scanRes.skippedUrls : [];
      await this.postIngest({
        items: [],
        skip_urls: skipUrls,
        mark_scan_done: true
      }).catch(() => {});

      WorkerLogger.info(
        'Documents',
        `Document portal scan complete (seeded=${totalSeeded}, uploaded=${totalUploaded}, added=${totalAdded})`
      );
      return { ran: true, ingested: totalAdded, seeded: totalSeeded };
    } finally {
      this.running = false;
    }
  }
}
