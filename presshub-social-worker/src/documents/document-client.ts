import { WorkerLogger } from '../logger';
import {
  DocumentPortalTarget,
  DownloadedDocumentItem,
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
  ) => Promise<DownloadedDocumentItem[]>;
}

export class DocumentPortalClient {
  private readonly wpUrl: string;
  private readonly workerSecret: string;
  private readonly fetchFn: typeof fetch;
  private readonly scanFn: (
    targets: DocumentPortalTarget[],
    knownUrls: string[],
    maxBytes: number
  ) => Promise<DownloadedDocumentItem[]>;
  private running = false;

  constructor(options: DocumentPortalClientOptions) {
    this.wpUrl = options.wpUrl.trim().replace(/\/+$/, '');
    this.workerSecret = options.workerSecret.trim();
    this.fetchFn = options.fetchFn || globalThis.fetch;
    this.scanFn = options.scanFn || scanDocumentPortals;
  }

  public async runOnce(force = false): Promise<{ ran: boolean; ingested: number }> {
    if (this.running) {
      return { ran: false, ingested: 0 };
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
        return { ran: false, ingested: 0 };
      }

      const plan = (await planResp.json()) as DocumentPortalPlan;
      if (!plan.due || !Array.isArray(plan.targets) || plan.targets.length === 0) {
        return { ran: false, ingested: 0 };
      }

      const items = await this.scanFn(
        plan.targets,
        Array.isArray(plan.known_urls) ? plan.known_urls : [],
        typeof plan.max_bytes === 'number' && plan.max_bytes > 0 ? plan.max_bytes : 15728640
      );

      const ingestResp = await this.fetchFn(
        `${this.wpUrl}/wp-json/presshub-social/v1/documents/ingest`,
        {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-PressHub-Worker-Secret': this.workerSecret
          },
          body: JSON.stringify({ items })
        }
      );
      if (!ingestResp.ok) {
        WorkerLogger.warn('Documents', `Ingest failed: HTTP ${ingestResp.status}`);
        return { ran: true, ingested: 0 };
      }

      const result = (await ingestResp.json()) as { added?: number };
      const added = Number(result?.added || 0);
      WorkerLogger.info('Documents', `Document portal scan complete (uploaded=${items.length}, added=${added})`);
      return { ran: true, ingested: added };
    } finally {
      this.running = false;
    }
  }
}
