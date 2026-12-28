/**
 * Browser scanner for the Trending in Cyprus roundup.
 *
 * WordPress sends ready-made URLs (an X search on the Top tab, TikTok video
 * searches, Facebook Pages). Each page is opened in an isolated browser with
 * the platform's *reader* session, the JSON it loads is captured, and the
 * posts are returned with their engagement counts. Pages are visited slowly,
 * one at a time, exactly like the Social Monitor.
 */
import { connectOrLaunchChrome, ChromeConnection, ensureKeeperTab, hasVisibleChallenge } from '../automation/browser-helper';
import { WorkerLogger } from '../logger';
import { challengeBackoffUntil, clearChallenge, isChallengeError, recordChallenge } from '../automation/challenge-backoff';
import { parseTikTokItemList, parseXGraphql, parseXHtml, PostMetrics, ScannedPost } from '../monitor/parsers';
import { isProfileInUseError, isReaderCdpUnreachableError, resolveReaderCdpUrl, resolveReaderProfileDir, resolveReaderSession, withTimeout } from '../monitor/scanner';
import { parseFacebookStories, splitFacebookPayload } from './facebook-parser';
import { warmUp, warmUpUrl } from '../automation/warm-up';
import type { Page, Response } from 'playwright';

export { warmUpUrl };

export type TrendingPlatform = 'x' | 'tiktok' | 'facebook';

export interface TrendingTarget {
  platform: TrendingPlatform;
  url: string;
  label?: string;
  /** BCP-47 locale sent as Accept-Language for topic-scoped research searches (#565). */
  locale?: string;
}

export interface TrendingPlan {
  enabled: boolean;
  due: boolean;
  run_id: string;
  targets: TrendingTarget[];
  max_age_hours: number;
  max_per_platform: number;
}

export interface TrendingPost {
  platform: TrendingPlatform;
  id: string;
  handle: string;
  author_name: string;
  url: string;
  text: string;
  created_at: string;
  media: { type: 'video' | 'image' | 'none'; duration_sec: number };
  metrics: PostMetrics;
  thumbnail?: string;
}

export interface TrendingError {
  platform: string;
  url: string;
  error: string;
}

export interface TrendingScanResult {
  posts: TrendingPost[];
  errors: TrendingError[];
}

export type TrendingScanFn = (plan: TrendingPlan) => Promise<TrendingScanResult>;

const RESPONSE_MATCH: Record<TrendingPlatform, RegExp> = {
  // SearchByRawQuery replaced SearchTimeline in late 2026, and in December 2026
  // the web app moved from x.com/i/api/graphql to api.x.com/graphql.
  x: /(?:x\.com\/i\/api|api\.x\.com)\/graphql\/[^/]+\/(\w*Search\w*)(?=[?#]|$)/,
  tiktok: /\/api\/(search\/(item|general)\/full|challenge\/item_list)\//,
  facebook: /facebook\.com\/api\/graphql\/?/
};

/** Server-rendered search queries inside an X search page's HTML. */
const X_SSR_SEARCH_RE = /Search/;

const SCROLLS: Record<TrendingPlatform, number> = { x: 4, tiktok: 3, facebook: 4 };

function sleep(ms: number): Promise<void> {
  return new Promise((r) => setTimeout(r, ms));
}

function jitter(minMs: number, maxMs: number): number {
  return minMs + Math.floor(Math.random() * (maxMs - minMs));
}

const ZERO: PostMetrics = { likes: 0, comments: 0, shares: 0, views: 0 };

/** Monitor-parser post → trending wire post (drops worker-only fields). */
export function fromScanned(p: ScannedPost): TrendingPost {
  return {
    platform: p.platform,
    id: p.id,
    handle: p.handle,
    author_name: p.author_name,
    url: p.url,
    text: p.text,
    created_at: p.created_at,
    media: p.media,
    metrics: p.metrics || { ...ZERO },
    ...(p.thumbnail ? { thumbnail: p.thumbnail } : {})
  };
}

/** Parse one captured response body for a platform. */
export function parseTrendingBody(platform: TrendingPlatform, body: string): TrendingPost[] {
  if (platform === 'facebook') {
    return parseFacebookStories(splitFacebookPayload(body));
  }
  let json: any;
  try {
    json = JSON.parse(body);
  } catch {
    return [];
  }
  const posts = platform === 'x' ? parseXGraphql(json, 0) : parseTikTokItemList(json, 0);
  return posts.filter((p) => !p.pinned).map(fromScanned);
}

/**
 * Keep posts inside the age window, best engagement first, at most `limit` per platform.
 */
export function trimTrending(posts: TrendingPost[], maxAgeHours: number, limit: number, now = Date.now()): TrendingPost[] {
  const floor = now - maxAgeHours * 3600 * 1000;
  const eng = (p: TrendingPost) => p.metrics.likes + 2 * p.metrics.comments + 3 * p.metrics.shares;
  const byPlatform = new Map<string, TrendingPost[]>();
  const seen = new Set<string>();
  for (const p of posts) {
    const key = `${p.platform}:${p.id}`;
    if (seen.has(key) || Date.parse(p.created_at) < floor) continue;
    seen.add(key);
    const list = byPlatform.get(p.platform) || [];
    list.push(p);
    byPlatform.set(p.platform, list);
  }
  const out: TrendingPost[] = [];
  for (const list of byPlatform.values()) {
    out.push(...list.sort((a, b) => eng(b) - eng(a)).slice(0, Math.max(1, limit)));
  }
  return out;
}

/** A response body that never finishes (a stream) must not hold the scan. */
const BODY_TIMEOUT_MS = 10000;

/** A tweet as read from the rendered search page (fallback when no API response is readable). */
export interface ShownXPost {
  href: string;
  name: string;
  text: string;
  datetime: string;
  replies: string;
  reposts: string;
  likes: string;
  views: string;
  image: string;
  pinned?: boolean;
  isReply?: boolean;
}

/**
 * Runs in the page: the tweets on screen. Counts come from the action buttons'
 * aria-labels ("45 Likes. Like", "45 Μου αρέσει"), whose first number does not
 * depend on the interface language. Reads both the old markup
 * (article[data-testid="tweet"], <time>) and the December 2026 web app (plain
 * <article>, [data-engagement-action] buttons, no timestamps: the date then
 * comes from the post id, see fromShownX).
 */
export function readXArticles(): ShownXPost[] {
  const doc: any = (globalThis as any).document;
  const label = (root: any, sel: string): string => (root.querySelector(sel)?.getAttribute('aria-label') || '').trim();
  const out: ShownXPost[] = [];
  doc.querySelectorAll('article').forEach((a: any) => {
    // Reposts wrap the original in a second <article>, quotes nest one: skip inner ones and reposts.
    if (a.parentElement && a.parentElement.closest('article')) return;
    const socialEl = a.querySelector('[data-testid="socialContext"]');
    const socialText = (socialEl?.textContent || '').trim();
    const isPinned = /pinned|καρφιτσωμ/i.test(socialText) || Boolean(a.querySelector('svg[data-icon="icon-pin"], svg[data-icon="icon-pin-fill"]'));
    if ((socialEl && !isPinned) || a.querySelector(':scope > div > span > svg[data-icon="icon-repost-fill"]')) return;
    const links = Array.from(a.querySelectorAll('a[href*="/status/"]')) as any[];
    const time = a.querySelector('a[href*="/status/"] time');
    const link = time ? time.closest('a') : links.find((l) => l.closest('article') === a && /^\/[A-Za-z0-9_]{1,15}\/status\/\d+$/.test(l.getAttribute('href') || ''));
    if (!link) return;
    const group = a.querySelector('[role="group"][aria-label]');
    const groupLabel = group ? String(group.getAttribute('aria-label') || '') : '';
    const viewsPart = groupLabel.split(',').find((x: string) => /view|προβολ/i.test(x)) || '';
    const textEl = a.querySelector('[data-testid="tweetText"]') || a.querySelector('div[dir="auto"][lang]');
    const isReply = Array.from(a.querySelectorAll('div, span')).some((el: any) => {
      if (el.closest('article') !== a) return false;
      if (textEl && textEl.contains(el)) return false;
      const t = (el.textContent || '').trim();
      return /^(Replying to|Απάντηση στ(?:ον|ην|ο))\s+@/i.test(t);
    });
    out.push({
      href: link.getAttribute('href') || '',
      name: (a.querySelector('[data-testid="User-Name"] span')?.textContent || a.querySelector('a[href^="/"] .font-bold')?.textContent || '').trim(),
      text: textEl?.innerText ?? textEl?.textContent ?? '',
      datetime: time?.getAttribute('datetime') || '',
      replies: label(a, '[data-testid="reply"]') || label(a, '[data-engagement-action="reply"] button'),
      reposts: label(a, '[data-testid="retweet"]') || label(a, '[data-testid="unretweet"]') || label(a, '[data-engagement-action="retweet"] button'),
      likes: label(a, '[data-testid="like"]') || label(a, '[data-testid="unlike"]') || label(a, '[data-engagement-action="like"] button'),
      views: a.querySelector('a[href$="/analytics"]')?.getAttribute('aria-label') || viewsPart,
      image: (a.querySelector('[data-testid="tweetPhoto"] img') || a.querySelector('img[src*="pbs.twimg.com/media/"]'))?.src || '',
      pinned: isPinned || undefined,
      isReply: isReply || undefined
    });
  });
  return out;
}

/** When X shows no timestamp: a post id (snowflake) holds its creation time. */
export function xIdTime(id: string): number {
  try {
    return Number(BigInt(id) >> BigInt(22)) + 1288834974657;
  } catch {
    return NaN;
  }
}

/** First number in an aria-label: "1,234 Likes" → 1234, "1.2K" → 1200, "3 M" → 3000000. */
export function labelCount(label: string): number {
  // The suffix must end the token, so "45 κοινοποιήσεις" is 45, not 45 thousand.
  const m = /(\d[\d.,]*)\s*(χιλ|εκ|[KkMmΚκΧχ])?(?![A-Za-z\u0370-\u03FF\u1F00-\u1FFF])/.exec(label || '');
  if (!m) return 0;
  const raw = m[1];
  const suffix = (m[2] || '').toLowerCase();
  const mult = suffix === 'k' || suffix === 'κ' || suffix === 'χ' || suffix === 'χιλ' ? 1000 : suffix === 'm' || suffix === 'εκ' ? 1000000 : 1;
  const n = mult > 1 ? Number(raw.replace(',', '.')) : Number(raw.replace(/[.,]/g, ''));
  return Number.isFinite(n) && n > 0 ? Math.round(n * mult) : 0;
}

/** Page-read tweets → trending posts (bad or incomplete rows dropped). */
export function fromShownX(rows: ShownXPost[]): TrendingPost[] {
  const out: TrendingPost[] = [];
  for (const r of rows || []) {
    if (r.pinned) continue;
    const m = /^\/([A-Za-z0-9_]{1,15})\/status\/(\d+)/.exec(r.href || '');
    if (!m) continue;
    const created = r.datetime ? Date.parse(r.datetime) : xIdTime(m[2]);
    if (isNaN(created)) continue;
    out.push({
      platform: 'x',
      id: m[2],
      handle: m[1].toLowerCase(),
      author_name: r.name || m[1],
      url: `https://x.com/${m[1]}/status/${m[2]}`,
      text: (r.text || '').trim(),
      created_at: new Date(created).toISOString(),
      media: { type: r.image ? 'image' : 'none', duration_sec: 0 },
      metrics: { likes: labelCount(r.likes), comments: labelCount(r.replies), shares: labelCount(r.reposts), views: labelCount(r.views) },
      ...(/^https:\/\//.test(r.image || '') ? { thumbnail: r.image } : {})
    });
  }
  return out;
}

const MAX_KEPT_TRENDING_TABS = 6;
const keptTrendingTabs = new Map<string, Page>();

function normalizeTabUrl(raw: string): string {
  try {
    const u = new URL(raw);
    const path = u.pathname.replace(/\/+$/, '') || '/';
    return decodeURIComponent(`${u.origin}${path}${u.search}`).toLowerCase();
  } catch {
    return raw.trim().toLowerCase();
  }
}

/** Find an already-open tab in `pages` matching `targetUrl` (for reusing TikTok tag/search tabs). */
export function findReusableTrendingTab(pages: Page[], targetUrl: string): Page | undefined {
  const want = normalizeTabUrl(targetUrl);
  const mapped = keptTrendingTabs.get(want);
  if (mapped && !mapped.isClosed()) {
    return mapped;
  }
  keptTrendingTabs.delete(want);
  const byUrl = pages.find((p) => !p.isClosed() && normalizeTabUrl(p.url()) === want);
  if (byUrl) keptTrendingTabs.set(want, byUrl);
  return byUrl;
}

/** Close kept TikTok tabs no longer in `activeTargetUrls` or exceeding `maxTabs`. */
export async function pruneKeptTrendingTabs(activeTargetUrls: string[], maxTabs = MAX_KEPT_TRENDING_TABS): Promise<void> {
  const active = new Set(activeTargetUrls.map(normalizeTabUrl));
  for (const [key, page] of Array.from(keptTrendingTabs.entries())) {
    if (page.isClosed()) {
      keptTrendingTabs.delete(key);
      continue;
    }
    if (!active.has(key)) {
      keptTrendingTabs.delete(key);
      await page.close().catch(() => {});
    }
  }
  while (keptTrendingTabs.size > maxTabs) {
    const oldestKey = keptTrendingTabs.keys().next().value;
    if (oldestKey === undefined) break;
    const oldest = keptTrendingTabs.get(oldestKey);
    keptTrendingTabs.delete(oldestKey);
    if (oldest && !oldest.isClosed()) {
      await oldest.close().catch(() => {});
    }
  }
}

async function scanTrendingPage(conn: ChromeConnection, target: TrendingTarget): Promise<TrendingPost[]> {
  const keepTabOpen = conn.isExternalCdp && target.platform === 'tiktok';
  const targetKey = normalizeTabUrl(target.url);
  const existing = keepTabOpen ? findReusableTrendingTab(conn.context.pages(), target.url) : undefined;
  const page = existing || (await conn.context.newPage());
  if (keepTabOpen) {
    keptTrendingTabs.set(targetKey, page);
  }
  if (target.locale) {
    await page.setExtraHTTPHeaders({ 'Accept-Language': target.locale }).catch(() => {});
  }
  const found = new Map<string, TrendingPost>();
  const pending: Promise<void>[] = [];
  const add = (list: TrendingPost[]) => {
    for (const p of list) {
      const prev = found.get(p.id);
      if (!prev || prev.metrics.likes < p.metrics.likes) found.set(p.id, p);
    }
  };
  const handled = new Set<Response>();
  const onResponse = (res: Response) => {
    if (handled.has(res) || !RESPONSE_MATCH[target.platform].test(res.url())) return;
    handled.add(res);
    pending.push(
      withTimeout(res.text(), BODY_TIMEOUT_MS)
        .then((body) => add(parseTrendingBody(target.platform, body)))
        .catch(() => {})
    );
  };
  // X fetches its timelines through a service worker; Playwright reports those
  // responses on the context, not the page, so listen on both.
  page.on('response', onResponse);
  conn.context.on('response', onResponse);
  try {
    let nav: Response | null = null;
    if (existing && normalizeTabUrl(page.url()) === targetKey) {
      await page.evaluate('window.scrollTo(0, 0)').catch(() => {});
      nav = await page.reload({ waitUntil: 'domcontentloaded', timeout: 45000 });
    } else {
      nav = await page.goto(target.url, { waitUntil: 'domcontentloaded', timeout: 45000 });
    }
    const landed = page.url();
    if (/\/i\/flow\/login|\/login(\.php)?(\/|\?|$)|\/checkpoint\//.test(landed)) {
      throw new Error(`${target.platform} asked for a login (reader session missing or expired)`);
    }
    if (target.platform === 'x' && nav) {
      // X renders the first page of results on the server, inside the HTML.
      const html = await withTimeout(nav.text(), 15000).catch(() => '');
      add(parseXHtml(html, 0, X_SSR_SEARCH_RE).filter((p) => !p.pinned).map(fromScanned));
    }
    await sleep(jitter(4000, 7000));
    if (target.platform === 'facebook') {
      // The first posts of a Page come inside the HTML, not from GraphQL.
      const blobs: string[] = await page
        .$$eval('script[type="application/json"]', (els) => els.map((e) => e.textContent || ''))
        .catch(() => [] as string[]);
      for (const b of blobs) {
        if (b.includes('"post_id"')) add(parseTrendingBody('facebook', b));
      }
    }
    for (let i = 0; i < SCROLLS[target.platform]; i++) {
      if (target.platform === 'x') await page.keyboard.press('End').catch(() => {});
      await page.mouse.wheel(0, jitter(1800, 3200)).catch(() => {});
      await sleep(jitter(2500, 4500));
      await Promise.all(pending.splice(0));
    }
    await Promise.all(pending.splice(0));
    if (found.size === 0 && target.platform === 'x') {
      // Last resort when no search response could be read: the tweets on screen.
      const shown = await page.evaluate(readXArticles).catch(() => [] as ShownXPost[]);
      add(fromShownX(shown));
      if (found.size > 0) {
        WorkerLogger.info('Trending', `${target.label || target.url}: no search response read; took ${found.size} post(s) from the page.`);
      }
    }
    if (found.size === 0) {
      if (await hasVisibleChallenge(page, /verify to continue|drag the slider|captcha/i)) {
        throw new Error(`${target.platform} showed a verification challenge`);
      }
    }
  } finally {
    page.off('response', onResponse);
    conn.context.off('response', onResponse);
    if (keepTabOpen) {
      await page.evaluate("document.querySelectorAll('video').forEach(v => { v.muted = true; v.pause(); })").catch(() => {});
    } else {
      await ensureKeeperTab(conn);
      await page.close().catch(() => {});
    }
  }
  return Array.from(found.values());
}

/**
 * Default scanner using Playwright.
 */
export const browserTrendingScan: TrendingScanFn = async (plan: TrendingPlan) => {
  const posts: TrendingPost[] = [];
  const errors: TrendingError[] = [];
  const connections: Partial<Record<TrendingPlatform, ChromeConnection>> = {};
  const blocked = new Set<TrendingPlatform>();

  try {
    for (const target of plan.targets) {
      if (!RESPONSE_MATCH[target.platform] || blocked.has(target.platform)) continue;
      const paused = challengeBackoffUntil(target.platform);
      if (paused) {
        blocked.add(target.platform);
        errors.push({ platform: target.platform, url: target.url, error: `skipped: verification challenge back-off until ${new Date(paused).toISOString()}` });
        WorkerLogger.info('Trending', `${target.platform} skipped until ${new Date(paused).toISOString()} after a verification challenge.`);
        continue;
      }
      try {
        if (!connections[target.platform]) {
          const storageState = resolveReaderSession(target.platform);
          const cdpUrl = resolveReaderCdpUrl(target.platform);
          connections[target.platform] = await connectOrLaunchChrome({
            skipCdp: !cdpUrl,
            requireCdp: Boolean(cdpUrl),
            cdpUrl,
            userDataDir: resolveReaderProfileDir(target.platform, undefined, storageState),
            storageState
          });
          if (await warmUp(connections[target.platform] as ChromeConnection, target.platform)) {
            WorkerLogger.info('Trending', `${target.platform} home page opened before the searches.`);
          }
        }
        const got = await scanTrendingPage(connections[target.platform] as ChromeConnection, target);
        posts.push(...got);
        if (got.length > 0) clearChallenge(target.platform);
        WorkerLogger.info('Trending', `${target.label || target.url}: ${got.length} post(s).`);
      } catch (err: any) {
        errors.push({ platform: target.platform, url: target.url, error: err.message });
        if (isReaderCdpUnreachableError(err.message)) {
          WorkerLogger.warn('Trending', `${err.message}; skipping ${target.platform} for this cycle.`);
          blocked.add(target.platform);
        } else if (isProfileInUseError(err.message)) {
          WorkerLogger.warn('Trending', `${target.platform} reader profile is in use (e.g. login CLI open); skipping ${target.platform} for this cycle.`);
          blocked.add(target.platform);
        } else if (isChallengeError(err.message)) {
          recordChallenge(target.platform, 'Trending');
        } else {
          WorkerLogger.warn('Trending', `${target.label || target.url} failed: ${err.message}`);
        }
        // A login wall or a challenge will not go away on the next page of the same platform.
        if (isChallengeError(err.message) || /login/i.test(err.message)) blocked.add(target.platform);
      }
      await sleep(jitter(5000, 12000));
    }
  } finally {
    const activeTiktokUrls = plan.targets.filter((t) => t.platform === 'tiktok').map((t) => t.url);
    await pruneKeptTrendingTabs(activeTiktokUrls);
    for (const c of Object.values(connections)) {
      await c?.close().catch(() => {});
    }
  }
  return { posts: trimTrending(posts, plan.max_age_hours, plan.max_per_platform), errors };
};
