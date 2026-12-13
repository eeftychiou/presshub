import { WorkerLogger } from '../logger';
import {
  DocumentPortalTarget,
  ScanDocumentResult,
  scanDocumentPortals
} from './scanner';

export interface DocumentPortalPlan {
  due: boolean;
  targets: DocumentPortalTarget[];
  known_urls?: string[];
  max_bytes?: number;
}

export interface DocumentPortalClientOptions {
  wpUrl: string;
  workerSecret: string;
  fetchFn?: typeof fetch;
  scanFn?: (
    targets: DocumentPortalTarget[],
    knownUrls: string[],
    maxBytes: number
  ) => Promise<ScanDocumentResult>;
}

export class DocumentPortalClient {
  private readonly wpUrl: string;
  private readonly workerSecret: string;
  private readonly fetchFn: typeof fetch;
  private readonly scanFn: (
    targets: DocumentPortalTarget[],
    knownUrls: string[],
    maxBytes: number
  ) => Promise<ScanDocumentResult>;
  private running = false;

  constructor(options: DocumentPortalClientOptions) {
    this.wpUrl = options.wpUrl.trim().replace(/\/+$/, '');
    this.workerSecret = options.workerSecret.trim();
    this.fetchFn = options.fetchFn || globalThis.fetch;
    this.scanFn = options.scanFn || scanDocumentPortals;
  }

  private async postIngest(payload: Record<string, any>): Promise<{ ok: boolean; status: number; json?: any }> {
    const resp = await this.fetchFn(
      `${this.wpUrl}/wp-json/presshub-social/v1/documents/ingest`,
      {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-PressHub-Worker-Secret': this.workerSecret
        },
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
          headers: { 'X-PressHub-Worker-Secret': this.workerSecret }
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

      const { items, seededPortals } = await this.scanFn(
        plan.targets,
        Array.isArray(plan.known_urls) ? plan.known_urls : [],
        typeof plan.max_bytes === 'number' && plan.max_bytes > 0 ? plan.max_bytes : 15728640
      );

      let totalSeeded = 0;
      for (const seed of seededPortals) {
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
      }

      // Upload one document per request so large base64 payloads and Gemini
      // extraction never hit PHP/Cloudflare size or timeout limits.
      let totalAdded = 0;
      for (const item of items) {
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
      }

      // Stamp last_scan at the end of the cycle even if 0 items were uploaded or one failed.
      await this.postIngest({ items: [], mark_scan_done: true }).catch(() => {});

      WorkerLogger.info(
        'Documents',
        `Document portal scan complete (seeded=${totalSeeded}, uploaded=${items.length}, added=${totalAdded})`
      );
      return { ran: true, ingested: totalAdded, seeded: totalSeeded };
    } finally {
      this.running = false;
    }
  }
}
