/**
 * Editorial memory bridge: claims retain and recall jobs from WordPress and
 * forwards them to the local Hindsight 0.8.5 instance.
 *
 * Routes (presshub-social/v1, worker secret):
 *   POST /worker/memory/claim     { kinds } -> { enabled: boolean, job: null | MemoryJob }
 *   POST /worker/memory/complete  { id, attempt?, memories?, invalidated?, missing? }
 *   POST /worker/memory/fail      { id, attempt?, error }
 */
import { WorkerLogger } from '../logger';

export interface MemoryTimeouts {
  /** Claim, bank setup, complete, and failure report (default 30 s). */
  requestMs: number;
  /**
   * Whole Hindsight retain, from the request until its operation completes
   * (default 55 min, under WordPress's 60-minute claim since plugin 2.104.0).
   * A big dossier day on Flex took over 25 min; a retry while Hindsight
   * still works on the first try pays for the day twice.
   */
  retainMs: number;
  /** Gap between checks of a retain operation (default 5 s). */
  pollMs: number;
  /**
   * Hindsight recall call (default 4 min).
   * CT 109's CPU cross-encoder reranking over 300 candidates takes ~115-119s,
   * so 120s left almost no headroom under normal load.
   */
  recallMs: number;
  /** Interactive/editor search call (default 2 min). */
  searchMs: number;
}

export const DEFAULT_MEMORY_TIMEOUTS: MemoryTimeouts = {
  requestMs: 30_000,
  retainMs: 3_300_000,
  pollMs: 5_000,
  recallMs: 240_000,
  searchMs: 120_000
};

export interface MemoryDocument {
  document_id: string;
  content: string;
  timestamp: string;
  context?: string;
  metadata?: Record<string, unknown>;
  tags?: string[];
}

export interface MemoryRetainJob {
  id: number | string;
  kind: 'retain';
  attempt?: number;
  bank?: string;
  /** Retain mission from PressHub Settings (plugin 2.105.0+). */
  mission?: string;
  documents: MemoryDocument[];
}

export interface MemoryRecallJob {
  id: number | string;
  kind: 'recall';
  attempt?: number;
  bank?: string;
  mission?: string;
  query: string;
  limit: number;
  date: string;
}

/** Editor correction (plugin 2.111.0+): find memories about a corrected fact. */
export interface MemorySearchJob {
  id: number | string;
  kind: 'search';
  attempt?: number;
  bank?: string;
  mission?: string;
  queries: string[];
  limit: number;
}

/** Editor correction: mark memories that state a wrong fact as invalidated. */
export interface MemoryInvalidateJob {
  id: number | string;
  kind: 'invalidate';
  attempt?: number;
  bank?: string;
  mission?: string;
  memory_ids: string[];
  reason?: string;
}

/** Editor correction removed: delete its document (and the memories made from it). */
export interface MemoryForgetJob {
  id: number | string;
  kind: 'forget';
  attempt?: number;
  bank?: string;
  mission?: string;
  document_ids: string[];
}

export type MemoryJob = MemoryRetainJob | MemoryRecallJob | MemorySearchJob | MemoryInvalidateJob | MemoryForgetJob;

/** Job kinds this worker runs; WordPress hands out only these. */
export const MEMORY_JOB_KINDS = ['retain', 'recall', 'search', 'invalidate', 'forget'] as const;

export interface RecalledMemory {
  /** Hindsight memory id (lets WordPress drop an invalidated memory from its caches). */
  id: string;
  text: string;
  date: string;
  document_id: string;
  metadata: Record<string, unknown>;
}

export interface MemoryBridgeOptions {
  wpUrl: string;
  workerSecret: string;
  hindsightUrl?: string;
  fetchFn?: typeof fetch;
  timeouts?: Partial<MemoryTimeouts>;
  maxJobsPerRun?: number;
  /** Waits between operation checks (tests pass a fake). */
  sleepFn?: (ms: number) => Promise<void>;
}

export interface MemoryRunResult {
  ran: boolean;
  retained: number;
  recalled: number;
  failed: number;
}

const RETAIN_MISSION =
  'PressHub\'s news coverage in Greek, English and Turkish: Cyprus and the Turkish Cypriot community, Greece, Turkey, the EU and Europe, and international news. Who did what, when, and what was claimed.';

/** Turns an aborted fetch into a readable error. */
function timeoutError(err: any, what: string, ms: number): Error {
  if (err && (err.name === 'TimeoutError' || err.name === 'AbortError')) {
    return new Error(`${what} timed out after ${Math.round(ms / 1000)} s`);
  }
  return err instanceof Error ? err : new Error(String(err));
}

/** Converts every metadata value to a string, as Hindsight requires. */
function stringifyMetadata(meta: unknown): Record<string, string> {
  if (!meta || typeof meta !== 'object' || Array.isArray(meta)) return {};
  const out: Record<string, string> = {};
  for (const [key, val] of Object.entries(meta as Record<string, unknown>)) {
    out[key] = val === null || val === undefined ? '' : String(val);
  }
  return out;
}

/** The claim's attempt, sent back so WordPress can refuse an answer from a claim that timed out. */
function attemptField(job: MemoryJob): { attempt?: number } {
  const n = Number(job.attempt);
  return Number.isInteger(n) && n > 0 ? { attempt: n } : {};
}

export class MemoryBridge {
  private readonly wpUrl: string;
  private readonly secret: string;
  private readonly hindsightUrl: string;
  private readonly fetchFn: typeof fetch;
  private readonly timeouts: MemoryTimeouts;
  private readonly maxJobsPerRun: number;
  private readonly sleepFn: (ms: number) => Promise<void>;
  /** Bank => the retain mission Hindsight was last given by this process. */
  private readonly ensuredBanks = new Map<string, string>();
  private running = false;

  constructor(options: MemoryBridgeOptions) {
    this.wpUrl = options.wpUrl.trim().replace(/\/+$/, '');
    this.secret = options.workerSecret.trim();
    const rawHindsight = (options.hindsightUrl ?? process.env.PRESSHUB_HINDSIGHT_URL ?? '').trim();
    this.hindsightUrl = (rawHindsight || 'http://127.0.0.1:9178').replace(/\/+$/, '');
    this.fetchFn = options.fetchFn || globalThis.fetch;
    this.timeouts = { ...DEFAULT_MEMORY_TIMEOUTS, ...(options.timeouts || {}) };
    this.sleepFn = options.sleepFn || ((ms: number) => new Promise((resolve) => setTimeout(resolve, ms)));
    this.maxJobsPerRun =
      typeof options.maxJobsPerRun === 'number' && options.maxJobsPerRun > 0
        ? Math.floor(options.maxJobsPerRun)
        : 5;
  }

  /** fetch with a time limit; a timeout throws "<what> timed out after N s". */
  private async timedFetch(url: string, init: any, ms: number, what: string): Promise<Response> {
    try {
      return await this.fetchFn(url, { ...init, signal: AbortSignal.timeout(ms) });
    } catch (err: any) {
      throw timeoutError(err, what, ms);
    }
  }

  private wpHeaders(extra: Record<string, string> = {}): Record<string, string> {
    return {
      'Content-Type': 'application/json',
      'X-PressHub-Secret': this.secret,
      Authorization: `Bearer ${this.secret}`,
      ...extra
    };
  }

  private wpEndpoint(route: string): string {
    return `${this.wpUrl}/wp-json/presshub-social/v1/worker/memory/${route}`;
  }

  private bankBase(bank: string): string {
    return `${this.hindsightUrl}/v1/default/banks/${encodeURIComponent(bank)}`;
  }

  private async claim(): Promise<MemoryJob | null> {
    const res = await this.timedFetch(
      this.wpEndpoint('claim'),
      { method: 'POST', headers: this.wpHeaders(), body: JSON.stringify({ kinds: MEMORY_JOB_KINDS }) },
      this.timeouts.requestMs,
      'Claiming a memory job'
    );
    if (!res.ok) {
      // 404: the WordPress plugin is older than this worker.
      if (res.status !== 404) {
        WorkerLogger.warn('Memory', `Claim failed with HTTP ${res.status}`);
      }
      return null;
    }
    const body: any = await res.json().catch(() => null);
    if (!body || body.enabled === false || !body.job) {
      return null;
    }
    const job = body.job;
    if (job.id === undefined || job.id === null || !(MEMORY_JOB_KINDS as readonly string[]).includes(job.kind)) {
      return null;
    }
    // Plugin 2.105.0+: the mission set in PressHub Settings; older plugins send none.
    const mission = typeof body.mission === 'string' ? body.mission.trim().slice(0, 1000) : '';
    return { ...job, mission } as MemoryJob;
  }

  /** Sets the bank's retain mission when this process has not yet given it this one. */
  private async ensureBank(bank: string, wanted = ''): Promise<void> {
    const mission = wanted || RETAIN_MISSION;
    if (this.ensuredBanks.get(bank) === mission) return;
    const res = await this.timedFetch(
      this.bankBase(bank),
      {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ retain_mission: mission })
      },
      this.timeouts.requestMs,
      'Ensuring Hindsight bank'
    );
    if (!res.ok && res.status !== 409) {
      const bodyText = await res.text().catch(() => '');
      throw new Error(`Hindsight bank setup failed with HTTP ${res.status}: ${bodyText.slice(0, 200)}`);
    }
    this.ensuredBanks.set(bank, mission);
    WorkerLogger.info('Memory', `Bank "${bank}" retain mission set (${mission.length} characters).`);
  }

  private async handleRetain(job: MemoryRetainJob, bank: string): Promise<void> {
    const documents = Array.isArray(job.documents) ? job.documents : [];
    const items = documents.map((d) => ({
      content: String(d.content ?? ''),
      timestamp: String(d.timestamp ?? ''),
      document_id: String(d.document_id ?? ''),
      context: d.context || 'PressHub daily dossier',
      metadata: stringifyMetadata(d.metadata),
      tags: Array.isArray(d.tags) ? d.tags : [],
      update_mode: 'replace'
    }));

    // Async: a long synchronous retain outlives Node's 300 s wait for response
    // headers, so start an operation and poll it instead.
    const started = Date.now();
    const res = await this.timedFetch(
      `${this.bankBase(bank)}/memories`,
      {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ items, async: true })
      },
      this.timeouts.requestMs,
      'Hindsight retain'
    );
    if (!res.ok) {
      const bodyText = await res.text().catch(() => '');
      throw new Error(`Hindsight retain failed with HTTP ${res.status}: ${bodyText.slice(0, 200)}`);
    }
    const body: any = await res.json().catch(() => null);
    // Hindsight 0.8.5: operation_id, or operation_ids when items form several strategy groups.
    const ids: string[] = Array.isArray(body?.operation_ids) && body.operation_ids.length
      ? body.operation_ids.map(String)
      : body?.operation_id
      ? [String(body.operation_id)]
      : [];
    for (const id of ids) {
      await this.waitForOperation(bank, id, started);
    }
  }

  /** Polls a Hindsight operation until it completes; throws on failure or after retainMs. */
  private async waitForOperation(bank: string, operationId: string, started: number): Promise<void> {
    const url = `${this.bankBase(bank)}/operations/${encodeURIComponent(operationId)}`;
    for (;;) {
      if (Date.now() - started > this.timeouts.retainMs) {
        throw new Error(`Hindsight retain timed out after ${Math.round(this.timeouts.retainMs / 1000)} s (operation ${operationId})`);
      }
      await this.sleepFn(this.timeouts.pollMs);
      let res: Response;
      try {
        res = await this.timedFetch(url, { method: 'GET' }, this.timeouts.requestMs, 'Checking the Hindsight retain');
      } catch (err: any) {
        // Hindsight can be slow to answer while it works; keep waiting until retainMs.
        WorkerLogger.debug('Memory', `Operation ${operationId}: check failed (${err?.message || err}), waiting.`);
        continue;
      }
      if (res.status === 404) {
        throw new Error(`Hindsight lost retain operation ${operationId}`);
      }
      if (!res.ok) continue;
      const op: any = await res.json().catch(() => null);
      const status = String(op?.status || '').toLowerCase();
      if (status === 'completed') return;
      // pending (also while Hindsight waits to retry it) and processing: keep waiting.
      if (status === 'failed' || status === 'cancelled' || status === 'not_found') {
        const reason = String(op?.error_message || '').slice(0, 200);
        throw new Error(`Hindsight retain operation ${operationId} ${status === 'failed' ? 'failed' : `is ${status}`}${reason ? `: ${reason}` : ''}`);
      }
    }
  }

  private async handleRecall(job: MemoryRecallJob, bank: string): Promise<RecalledMemory[]> {
    const startedAt = Date.now();
    const res = await this.timedFetch(
      `${this.bankBase(bank)}/memories/recall`,
      {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          query: job.query,
          budget: 'mid',
          max_tokens: 4096,
          query_timestamp: `${job.date}T23:59:59Z`
        })
      },
      this.timeouts.recallMs,
      'Hindsight recall'
    );
    if (!res.ok) {
      const bodyText = await res.text().catch(() => '');
      throw new Error(`Hindsight recall failed with HTTP ${res.status}: ${bodyText.slice(0, 200)}`);
    }

    const raw: any = await res.json().catch(() => null);
    const list: any[] = Array.isArray(raw)
      ? raw
      : Array.isArray(raw?.results)
      ? raw.results
      : Array.isArray(raw?.memories)
      ? raw.memories
      : [];

    const elapsedSec = ((Date.now() - startedAt) / 1000).toFixed(1);
    WorkerLogger.info('Memory', `Job #${job.id}: recalled ${list.length} memories in ${elapsedSec}s.`);

    const mapped: RecalledMemory[] = list.map((item: any) => ({
      id: String(item?.id ?? ''),
      text: String(item?.text ?? ''),
      date: String(item?.occurred_start || item?.mentioned_at || ''),
      document_id: String(item?.document_id || ''),
      metadata: item?.metadata && typeof item.metadata === 'object' && !Array.isArray(item.metadata) ? item.metadata : {}
    }));

    const limit = Number(job.limit);
    return limit > 0 ? mapped.slice(0, limit * 3) : mapped;
  }

  /** Maps a Hindsight memory (recall result or list item) for WordPress. */
  private static toMemory(item: any): RecalledMemory {
    return {
      id: String(item?.id ?? ''),
      text: String(item?.text ?? ''),
      date: String(item?.occurred_start || item?.mentioned_at || item?.date || ''),
      document_id: String(item?.document_id || ''),
      metadata: item?.metadata && typeof item.metadata === 'object' && !Array.isArray(item.metadata) ? item.metadata : {}
    };
  }

  private static listOf(raw: any): any[] {
    if (Array.isArray(raw)) return raw;
    for (const key of ['items', 'results', 'memories', 'data']) {
      if (Array.isArray(raw?.[key])) return raw[key];
    }
    return [];
  }

  /**
   * Searches the bank for an editor's correction: a recall per query (meaning)
   * and, where Hindsight supports it, the memory list's text search (wording).
   * Merged by memory id, recall results first.
   */
  private async handleSearch(job: MemorySearchJob, bank: string): Promise<RecalledMemory[]> {
    const queries = (Array.isArray(job.queries) ? job.queries : []).map((q) => String(q).trim()).filter(Boolean).slice(0, 10);
    const limit = Number(job.limit) > 0 ? Math.min(100, Math.floor(Number(job.limit))) : 20;
    const found = new Map<string, RecalledMemory>();
    const add = (items: any[]) => {
      for (const item of items) {
        const m = MemoryBridge.toMemory(item);
        if (m.id && m.text && !found.has(m.id)) found.set(m.id, m);
      }
    };
    let answered = 0;
    let lastError = '';
    for (const query of queries) {
      const res = await this.timedFetch(
        `${this.bankBase(bank)}/memories/recall`,
        {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ query, budget: 'high', max_tokens: 8192 })
        },
        this.timeouts.searchMs,
        'Hindsight search (recall)'
      );
      if (res.ok) {
        answered++;
        add(MemoryBridge.listOf(await res.json().catch(() => null)).slice(0, limit));
      } else {
        lastError = `recall HTTP ${res.status}: ${(await res.text().catch(() => '')).slice(0, 200)}`;
      }
    }
    for (const query of queries) {
      const url = `${this.bankBase(bank)}/memories/list?q=${encodeURIComponent(query)}&limit=${limit}`;
      const res = await this.timedFetch(url, { method: 'GET' }, this.timeouts.searchMs, 'Hindsight search (list)');
      if (res.ok) {
        answered++;
        add(MemoryBridge.listOf(await res.json().catch(() => null)).slice(0, limit));
      } else if (res.status === 404 || res.status === 405 || res.status === 422) {
        break; // This Hindsight has no text search on the list; recall alone.
      }
    }
    if (answered === 0) {
      throw new Error(`Hindsight search failed: ${lastError || 'no answer'}`);
    }
    return [...found.values()];
  }

  /**
   * Invalidates memories (PATCH /memories/{id} { state: invalidated }); a
   * memory Hindsight no longer has is reported as missing. Throws when this
   * Hindsight cannot invalidate memories at all.
   */
  private async handleInvalidate(job: MemoryInvalidateJob, bank: string): Promise<{ invalidated: string[]; missing: string[] }> {
    const ids = (Array.isArray(job.memory_ids) ? job.memory_ids : []).map(String).filter((id) => /^[A-Za-z0-9_-]{1,64}$/.test(id));
    const invalidated: string[] = [];
    const missing: string[] = [];
    for (const id of ids) {
      const res = await this.timedFetch(
        `${this.bankBase(bank)}/memories/${encodeURIComponent(id)}`,
        {
          method: 'PATCH',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ state: 'invalidated', reason: String(job.reason || 'PressHub editor correction').slice(0, 300) })
        },
        this.timeouts.requestMs,
        'Hindsight invalidate'
      );
      if (res.ok) {
        invalidated.push(id);
        continue;
      }
      if (res.status === 405 || res.status === 501) {
        throw new Error(`This Hindsight cannot invalidate memories (PATCH /memories/{id} answered HTTP ${res.status}); update Hindsight`);
      }
      if (res.status === 404) {
        missing.push(id);
        continue;
      }
      const bodyText = await res.text().catch(() => '');
      throw new Error(`Hindsight invalidate failed with HTTP ${res.status}: ${bodyText.slice(0, 200)}`);
    }
    // Every id "missing": more likely the route does not exist than every memory gone.
    if (ids.length > 1 && missing.length === ids.length) {
      throw new Error('Hindsight answered 404 for every memory: this version may not support PATCH /memories/{id}; update Hindsight');
    }
    return { invalidated, missing };
  }

  /** Deletes documents and the memories made from them; one already gone is fine. */
  private async handleForget(job: MemoryForgetJob, bank: string): Promise<void> {
    for (const doc of Array.isArray(job.document_ids) ? job.document_ids : []) {
      const res = await this.timedFetch(
        `${this.bankBase(bank)}/documents/${encodeURIComponent(String(doc))}`,
        { method: 'DELETE' },
        this.timeouts.requestMs,
        'Hindsight document delete'
      );
      if (!res.ok && res.status !== 404) {
        const bodyText = await res.text().catch(() => '');
        throw new Error(`Hindsight document delete failed with HTTP ${res.status}: ${bodyText.slice(0, 200)}`);
      }
    }
  }

  private async reportComplete(
    job: MemoryJob,
    memories?: RecalledMemory[],
    extra: Record<string, unknown> = {}
  ): Promise<'ok' | 'conflict' | 'error'> {
    const payload: Record<string, unknown> = { id: job.id, ...attemptField(job), ...extra };
    if (memories !== undefined) {
      payload.memories = memories;
    }
    const res = await this.timedFetch(
      this.wpEndpoint('complete'),
      {
        method: 'POST',
        headers: this.wpHeaders(),
        body: JSON.stringify(payload)
      },
      this.timeouts.requestMs,
      'Completing memory job'
    );
    if (res.status === 409) {
      WorkerLogger.warn('Memory', `Job #${job.id}: complete returned HTTP 409 (superseded); skipping fail report.`);
      return 'conflict';
    }
    if (!res.ok) {
      const bodyText = await res.text().catch(() => '');
      throw new Error(`Complete failed with HTTP ${res.status}: ${bodyText.slice(0, 200)}`);
    }
    // { ok: false }: WordPress no longer holds this claim (expired or replaced); nothing to report.
    const body: any = await res.json().catch(() => null);
    if (body && body.ok === false) {
      WorkerLogger.warn('Memory', `Job #${job.id}: WordPress no longer holds this claim; result dropped.`);
      return 'conflict';
    }
    return 'ok';
  }

  private async reportFailure(job: MemoryJob, error: string): Promise<void> {
    await this.timedFetch(
      this.wpEndpoint('fail'),
      {
        method: 'POST',
        headers: this.wpHeaders(),
        body: JSON.stringify({ id: job.id, ...attemptField(job), error: error.slice(0, 500) })
      },
      this.timeouts.requestMs,
      'Reporting memory failure'
    ).catch((err: any) => {
      WorkerLogger.warn('Memory', `Reporting the failure of job #${job.id} failed: ${err.message}`);
    });
  }

  /** One cycle: claims and processes up to `maxJobsPerRun` memory jobs. Never throws. */
  public async runOnce(): Promise<MemoryRunResult> {
    if (this.running) {
      return { ran: false, retained: 0, recalled: 0, failed: 0 };
    }
    this.running = true;
    let retained = 0;
    let recalled = 0;
    let failed = 0;
    let ran = false;

    try {
      for (let i = 0; i < this.maxJobsPerRun; i++) {
        let job: MemoryJob | null = null;
        try {
          job = await this.claim();
        } catch (err: any) {
          WorkerLogger.warn('Memory', `Memory claim failed: ${err?.message || err}`);
          break;
        }
        if (!job) break;
        ran = true;

        const bank = (typeof job.bank === 'string' && job.bank.trim()) || 'presshub';
        try {
          await this.ensureBank(bank, typeof job.mission === 'string' ? job.mission : '');
          if (job.kind === 'retain') {
            WorkerLogger.info('Memory', `Job #${job.id}: retaining ${Array.isArray(job.documents) ? job.documents.length : 0} document(s) into bank "${bank}"...`);
            await this.handleRetain(job, bank);
            const status = await this.reportComplete(job);
            if (status === 'ok') retained++;
          } else if (job.kind === 'search') {
            WorkerLogger.info('Memory', `Job #${job.id}: searching bank "${bank}" for an editor correction...`);
            const memories = await this.handleSearch(job, bank);
            const status = await this.reportComplete(job, memories);
            if (status === 'ok') recalled++;
          } else if (job.kind === 'invalidate') {
            WorkerLogger.info('Memory', `Job #${job.id}: invalidating ${Array.isArray(job.memory_ids) ? job.memory_ids.length : 0} memory(ies) in bank "${bank}"...`);
            const result = await this.handleInvalidate(job, bank);
            const status = await this.reportComplete(job, undefined, result);
            if (status === 'ok') retained++;
          } else if (job.kind === 'forget') {
            WorkerLogger.info('Memory', `Job #${job.id}: deleting ${Array.isArray(job.document_ids) ? job.document_ids.length : 0} document(s) from bank "${bank}"...`);
            await this.handleForget(job, bank);
            const status = await this.reportComplete(job);
            if (status === 'ok') retained++;
          } else {
            WorkerLogger.info('Memory', `Job #${job.id}: recalling memories from bank "${bank}"...`);
            const memories = await this.handleRecall(job, bank);
            const status = await this.reportComplete(job, memories);
            if (status === 'ok') recalled++;
          }
        } catch (err: any) {
          const message = String(err?.message || err);
          WorkerLogger.warn('Memory', `Job #${job.id} (${job.kind}) failed: ${message}`);
          await this.reportFailure(job, message);
          failed++;
        }
      }
    } finally {
      this.running = false;
    }

    return { ran, retained, recalled, failed };
  }
}
