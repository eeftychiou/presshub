/**
 * Topic-scoped social search job client for research articles (#565, #554 slice 4).
 *
 * After the day's topics are chosen, WordPress queues one job per topic. The
 * worker claims it only by announcing the topic_social_search capability, reads
 * the search pages WordPress built from the topic's own query languages and
 * locales (X and TikTok, reusing the Trending Playwright scanner), and sends
 * the public posts back.
 *
 * Routes (presshub-social/v1, worker secret):
 *   POST /worker/social-search/claim     { capabilities: [ topic_social_search ] } -> { job: null | SocialSearchJob }
 *   POST /worker/social-search/complete  { id, attempt?, posts?, errors? }
 *   POST /worker/social-search/fail      { id, attempt?, error }
 */
import { WorkerLogger } from '../logger';
import { browserTrendingScan, TrendingPlan, TrendingPost, TrendingScanFn, TrendingTarget } from '../trending/scanner';

/** Worker capability required by WordPress before it hands out a topic social search job. */
export const SOCIAL_SEARCH_CAPABILITY = 'topic_social_search';

/** Job kind sent by WordPress. */
export const SOCIAL_SEARCH_JOB_KIND = 'topic_social_search';

export interface SocialSearchTarget extends TrendingTarget {
  language?: string;
  locale?: string;
  query?: string;
}

export interface SocialSearchJob {
  id: string;
  kind: typeof SOCIAL_SEARCH_JOB_KIND;
  attempt?: number;
  date?: string;
  slug?: string;
  language?: string;
  locale?: string;
  queries?: { query: string; language?: string; locale?: string }[];
  targets: SocialSearchTarget[];
  max_age_hours?: number;
  max_results?: number;
}

export interface SocialSearchClientOptions {
  wpUrl: string;
  workerSecret: string;
  fetchFn?: typeof fetch;
  scanFn?: TrendingScanFn;
}

export interface SocialSearchRunResult {
  ran: boolean;
  sent: number;
  accepted: number;
  failed: number;
}

const IDLE: SocialSearchRunResult = { ran: false, sent: 0, accepted: 0, failed: 0 };

export class SocialSearchClient {
  private readonly wpUrl: string;
  private readonly secret: string;
  private readonly fetchFn: typeof fetch;
  private readonly scanFn: TrendingScanFn;
  private running = false;

  constructor(options: SocialSearchClientOptions) {
    this.wpUrl = options.wpUrl.trim().replace(/\/+$/, '');
    this.secret = options.workerSecret.trim();
    this.fetchFn = options.fetchFn || globalThis.fetch;
    this.scanFn = options.scanFn || browserTrendingScan;
  }

  private wpHeaders(extra: Record<string, string> = {}): Record<string, string> {
    return {
      'Content-Type': 'application/json',
      'X-PressHub-Secret': this.secret,
      Authorization: `Bearer ${this.secret}`,
      ...extra,
    };
  }

  private endpoint(route: string): string {
    return `${this.wpUrl}/wp-json/presshub-social/v1/worker/social-search/${route}`;
  }

  private attemptField(job: SocialSearchJob): { attempt?: number } {
    const n = Number(job.attempt);
    return Number.isInteger(n) && n > 0 ? { attempt: n } : {};
  }

  private async claim(): Promise<SocialSearchJob | null> {
    const res = await this.fetchFn(this.endpoint('claim'), {
      method: 'POST',
      headers: this.wpHeaders(),
      body: JSON.stringify({ capabilities: [SOCIAL_SEARCH_CAPABILITY] }),
    });
    if (!res.ok) {
      // 404: the WordPress plugin is older than this worker.
      if (res.status !== 404) {
        WorkerLogger.warn('SocialSearch', `Claim failed with HTTP ${res.status}`);
      }
      return null;
    }
    const body: any = await res.json().catch(() => null);
    const job = body?.job;
    if (!job || typeof job !== 'object' || !job.id || job.kind !== SOCIAL_SEARCH_JOB_KIND || !Array.isArray(job.targets)) {
      return null;
    }
    return job as SocialSearchJob;
  }

  private async reportFail(job: SocialSearchJob, error: string): Promise<void> {
    try {
      await this.fetchFn(this.endpoint('fail'), {
        method: 'POST',
        headers: this.wpHeaders(),
        body: JSON.stringify({ id: job.id, ...this.attemptField(job), error: error.slice(0, 300) }),
      });
    } catch (err: any) {
      WorkerLogger.warn('SocialSearch', `Could not report failure for job ${job.id}: ${err?.message || err}`);
    }
  }

  /** One cycle. Does nothing unless WordPress has a topic social search job waiting. */
  public async runOnce(): Promise<SocialSearchRunResult> {
    if (this.running) {
      return IDLE;
    }
    this.running = true;
    let job: SocialSearchJob | null = null;
    try {
      job = await this.claim();
      if (!job) {
        return IDLE;
      }
      const targets = job.targets.filter((t) => t && typeof t.url === 'string' && (t.platform === 'x' || t.platform === 'tiktok' || t.platform === 'facebook'));
      if (targets.length === 0) {
        WorkerLogger.info('SocialSearch', `Job ${job.id}: no usable targets; reporting empty result.`);
        return await this.finish(job, [], []);
      }
      const plan: TrendingPlan = {
        enabled: true,
        due: true,
        run_id: String(job.id),
        targets: job.targets as TrendingTarget[],
        max_age_hours: Number(job.max_age_hours) > 0 ? Number(job.max_age_hours) : 24,
        max_per_platform: Number(job.max_results) > 0 ? Number(job.max_results) : 6,
      };
      WorkerLogger.info(
        'SocialSearch',
        `Job ${job.id} (${job.date || ''}/${job.slug || ''}, ${job.language || 'unknown'}/${job.locale || ''}): reading ${job.targets.length} page(s)...`
      );
      const scan = await this.scanFn(plan);
      const posts: TrendingPost[] = Array.isArray(scan?.posts) ? scan.posts : [];
      const errors = Array.isArray(scan?.errors) ? scan.errors : [];
      return await this.finish(job, posts, errors);
    } catch (err: any) {
      const message = err instanceof Error ? err.message : String(err);
      WorkerLogger.warn('SocialSearch', `Job ${job ? job.id : '?'} failed: ${message}`);
      if (job) {
        await this.reportFail(job, message);
      }
      return { ran: Boolean(job), sent: 0, accepted: 0, failed: job ? 1 : 0 };
    } finally {
      this.running = false;
    }
  }

  private async finish(job: SocialSearchJob, posts: TrendingPost[], errors: any[]): Promise<SocialSearchRunResult> {
    const res = await this.fetchFn(this.endpoint('complete'), {
      method: 'POST',
      headers: this.wpHeaders(),
      body: JSON.stringify({ id: job.id, ...this.attemptField(job), posts, errors }),
    });
    if (!res.ok) {
      WorkerLogger.warn('SocialSearch', `Sending results for job ${job.id} failed with HTTP ${res.status}`);
      await this.reportFail(job, `complete answered HTTP ${res.status}`);
      return { ran: true, sent: posts.length, accepted: 0, failed: 1 };
    }
    const body: any = await res.json().catch(() => ({}));
    const accepted = body?.ok === false ? 0 : posts.length;
    if (body?.ok === false) {
      WorkerLogger.warn('SocialSearch', `Job ${job.id}: WordPress refused the result (stale claim).`);
    } else {
      WorkerLogger.info('SocialSearch', `Job ${job.id}: sent ${posts.length} post(s).`);
    }
    return { ran: true, sent: posts.length, accepted, failed: body?.ok === false ? 1 : 0 };
  }
}
