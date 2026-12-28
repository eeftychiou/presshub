/**
 * Research topic social search (#565, worker 1.21.0+).
 *
 * WordPress queues a topic-scoped social search job after choosing a topic.
 * This client claims it from:
 *   POST /wp-json/presshub-social/v1/worker/social-search/claim
 *   POST /wp-json/presshub-social/v1/worker/social-search/complete
 *   POST /wp-json/presshub-social/v1/worker/social-search/fail
 * The claim declares the `research_social_search` capability, so an older
 * worker never receives the job. The scan reuses the Trending Playwright
 * search and uses the job's language and locale (never a hard-coded
 * `lang:el` or Cyprus).
 */
import { WorkerLogger } from '../logger';
import { browserTrendingScan, TrendingPlan, TrendingPost, TrendingScanFn, TrendingTarget } from '../trending/scanner';

export const SOCIAL_SEARCH_CAPABILITY = 'research_social_search';
export const SOCIAL_SEARCH_KIND = 'social_search';

export interface SocialSearchJob {
  id: number | string;
  kind?: string;
  attempt?: number;
  date?: string;
  slug?: string;
  query: string;
  language?: string;
  locale?: string;
  since?: string;
  until?: string;
  platforms?: string[];
  max_posts?: number;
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
  completed: boolean;
  errors: number;
}

const IDLE: SocialSearchRunResult = { ran: false, sent: 0, completed: false, errors: 0 };
const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
const DEFAULT_PLATFORMS = ['x', 'tiktok'];
const DEFAULT_MAX_POSTS = 12;

/** Build the search pages from the job's query/language/locale (pure, exported for tests). */
export function buildSocialSearchTargets(job: SocialSearchJob): TrendingTarget[] {
  const query = String(job.query || '').trim();
  if (!query) return [];
  const platforms = Array.isArray(job.platforms) && job.platforms.length
    ? job.platforms.map((p) => String(p).trim().toLowerCase()).filter(Boolean)
    : DEFAULT_PLATFORMS;
  const language = String(job.language || '').trim().toLowerCase().replace(/[^a-z]/g, '');
  const locale = String(job.locale || '').trim();
  const since = DATE_RE.test(String(job.since || '').trim()) ? String(job.since).trim() : '';
  const targets: TrendingTarget[] = [];
  if (platforms.includes('x')) {
    const clauses = [query];
    if (language) clauses.push(`lang:${language}`);
    if (since) clauses.push(`since:${since}`);
    clauses.push('-filter:replies -filter:retweets');
    const url = `https://x.com/search?q=${encodeURIComponent(clauses.join(' '))}&src=typed_query&f=top`;
    targets.push({
      platform: 'x',
      url,
      label: language ? `X search (${language})` : 'X search',
      ...(locale ? { locale } : {})
    });
  }
  if (platforms.includes('tiktok')) {
    targets.push({
      platform: 'tiktok',
      url: `https://www.tiktok.com/search/video?q=${encodeURIComponent(query)}`,
      label: 'TikTok search',
      ...(locale ? { locale } : {})
    });
  }
  return targets;
}

/** Build the Trending plan the shared scanner runs for one topic job. */
export function buildSocialSearchPlan(job: SocialSearchJob, now = Date.now()): TrendingPlan {
  const targets = buildSocialSearchTargets(job);
  const maxPosts = Number.isFinite(Number(job.max_posts)) && Number(job.max_posts) > 0
    ? Math.min(50, Math.floor(Number(job.max_posts)))
    : DEFAULT_MAX_POSTS;
  const since = DATE_RE.test(String(job.since || '').trim()) ? Date.parse(`${String(job.since).trim()}T00:00:00Z`) : NaN;
  const maxAgeHours = Number.isFinite(since) ? Math.max(24, Math.ceil((now - since) / 3600000) + 24) : 168;
  return {
    enabled: true,
    due: true,
    run_id: String(job.id ?? ''),
    targets,
    max_age_hours: maxAgeHours,
    max_per_platform: maxPosts
  };
}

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

  private headers(json = false): Record<string, string> {
    return {
      ...(json ? { 'Content-Type': 'application/json' } : {}),
      'X-PressHub-Secret': this.secret,
      Authorization: `Bearer ${this.secret}`
    };
  }

  private endpoint(route: string): string {
    return `${this.wpUrl}/wp-json/presshub-social/v1/worker/social-search/${route}`;
  }

  private async claim(): Promise<SocialSearchJob | null> {
    const res = await this.fetchFn(this.endpoint('claim'), {
      method: 'POST',
      headers: this.headers(true),
      body: JSON.stringify({ capabilities: [SOCIAL_SEARCH_CAPABILITY], kinds: [SOCIAL_SEARCH_KIND] })
    });
    if (!res.ok) {
      // 404: an older WordPress plugin has no social search endpoint.
      if (res.status !== 404) WorkerLogger.warn('ResearchSocialSearch', `Claim failed with HTTP ${res.status}`);
      return null;
    }
    const body: any = await res.json().catch(() => null);
    if (!body || body.enabled === false || !body.job) return null;
    const job = body.job as SocialSearchJob;
    if (job.id === undefined || job.id === null || (job.kind && job.kind !== SOCIAL_SEARCH_KIND)) return null;
    return job;
  }

  private async reportComplete(job: SocialSearchJob, posts: TrendingPost[]): Promise<boolean> {
    const res = await this.fetchFn(this.endpoint('complete'), {
      method: 'POST',
      headers: this.headers(true),
      body: JSON.stringify({ id: job.id, ...(job.attempt ? { attempt: job.attempt } : {}), posts })
    });
    if (!res.ok) {
      WorkerLogger.warn('ResearchSocialSearch', `Completing job ${job.id} failed with HTTP ${res.status}`);
      return false;
    }
    const body: any = await res.json().catch(() => ({}));
    return body?.ok !== false;
  }

  private async reportFailure(job: SocialSearchJob, error: string): Promise<void> {
    try {
      const res = await this.fetchFn(this.endpoint('fail'), {
        method: 'POST',
        headers: this.headers(true),
        body: JSON.stringify({ id: job.id, ...(job.attempt ? { attempt: job.attempt } : {}), error: error.slice(0, 500) })
      });
      if (!res.ok) WorkerLogger.warn('ResearchSocialSearch', `Reporting the failure of job ${job.id} failed with HTTP ${res.status}`);
    } catch (err: any) {
      WorkerLogger.warn('ResearchSocialSearch', `Reporting the failure of job ${job.id} failed: ${err.message}`);
    }
  }

  /** One cycle: claims and runs at most one topic social search job. Never throws. */
  public async runOnce(): Promise<SocialSearchRunResult> {
    if (this.running) return { ...IDLE };
    this.running = true;
    let job: SocialSearchJob | null = null;
    try {
      job = await this.claim();
      if (!job) return { ...IDLE };
      if (!String(job.query || '').trim()) {
        await this.reportFailure(job, 'missing query');
        return { ran: true, sent: 0, completed: false, errors: 1 };
      }
      const plan = buildSocialSearchPlan(job);
      WorkerLogger.info(
        'ResearchSocialSearch',
        `Job ${job.id}: searching ${plan.targets.length} page(s) for "${String(job.query).slice(0, 80)}" (${job.language || 'all languages'}, ${job.locale || 'default locale'}).`
      );
      const result = await this.scanFn(plan);
      const completed = await this.reportComplete(job, result.posts);
      if (completed) {
        WorkerLogger.info('ResearchSocialSearch', `Job ${job.id}: sent ${result.posts.length} post(s), ${result.errors.length} scan error(s).`);
      }
      return { ran: true, sent: result.posts.length, completed, errors: result.errors.length };
    } catch (err: any) {
      const message = String(err?.message || err);
      WorkerLogger.warn('ResearchSocialSearch', `Job ${job?.id ?? '?'} failed: ${message}`);
      if (job) await this.reportFailure(job, message);
      return { ran: true, sent: 0, completed: false, errors: 1 };
    } finally {
      this.running = false;
    }
  }
}
