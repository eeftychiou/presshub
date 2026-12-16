/**
 * Browser scanner for monitored X, TikTok and Facebook accounts.
 *
 * Opens each profile / Page (or one private X List) in an isolated browser that uses
 * the *reader* session, captures the JSON the page loads, and keeps posts
 * newer than the account's `since`. Pages are visited slowly, one at a time.
 */
import fs from 'fs';
import path from 'path';
import { connectOrLaunchChrome, ChromeConnection, ensureKeeperTab, hasVisibleChallenge } from '../automation/browser-helper';
import { getReaderSessionsDir, getSessionsDir } from '../automation/session-manager';
import { WorkerLogger } from '../logger';
import { challengeBackoffUntil, clearChallenge, isChallengeError, recordChallenge } from '../automation/challenge-backoff';
import { warmUp } from '../automation/warm-up';
import type { Response } from 'playwright';
import { MonitorPlatform, parseTikTokItemList, parseXDomArticles, parseXGraphql, parseXHtml, RawXDomArticle, ScannedPost } from './parsers';
import { FacebookPost, parseFacebookStories, splitFacebookPayload } from '../trending/facebook-parser';

export interface ScanTarget {
  source_id?: string;
  platform: MonitorPlatform;
  handle: string;
  name?: string;
  url: string;
  since: string;
}

export interface ScanPlan {
  enabled: boolean;
  due: boolean;
  targets: ScanTarget[];
  x_list_url?: string;
  x_list_since?: string | null;
  max_posts_per_account: number;
  max_age_hours: number;
  transcribe_videos: boolean;
  max_video_seconds: number;
  max_video_mb: number;
  /** Set by the worker when it transcribes long videos itself: scan with this larger size cap. */
  local_max_mb?: number;
}

export interface ScanError {
  platform: string;
  handle?: string;
  url: string;
  error: string;
}

export interface ScanSession {
  posts: ScannedPost[];
  errors: ScanError[];
  /**
   * Download one post's video (bytes) through the same browser, or null.
   * maxBytes defaults to the plan's Gemini cap; smallestFirst picks the
   * lightest source (enough for speech-to-text).
   */
  download: (post: ScannedPost, opts?: DownloadOptions) => Promise<{ bytes: Buffer; mime: string } | null>;
  close: () => Promise<void>;
}

export interface DownloadOptions {
  maxBytes?: number;
  smallestFirst?: boolean;
}

export type ScanFn = (plan: ScanPlan) => Promise<ScanSession>;

/** Order a post's video sources for download: biggest that fits first, or smallest first. Unknown sizes go last. */
export function orderVideoSources<T extends { estimatedBytes?: number }>(sources: T[], maxBytes: number, smallestFirst = false): T[] {
  const known = sources.filter((s) => (s.estimatedBytes || 0) > 0 && (s.estimatedBytes || 0) <= maxBytes);
  const unknown = sources.filter((s) => !((s.estimatedBytes || 0) > 0));
  known.sort((a, b) => (smallestFirst ? 1 : -1) * ((a.estimatedBytes || 0) - (b.estimatedBytes || 0)));
  return [...known, ...unknown];
}

const SESSION_PLATFORM: Record<string, string> = { x: 'twitter', tiktok: 'tiktok', facebook: 'facebook' };

/**
 * Reader session file for a platform: `<monitor sessions dir>/<platform>-session.json`.
 * The monitor sessions dir is PRESSHUB_MONITOR_SESSIONS_DIR, else `sessions-reader`
 * next to the posting sessions. Falls back to the posting session (with a warning).
 */
export function resolveReaderSession(platform: 'x' | 'tiktok' | 'facebook', postingSessionsDir?: string): string | undefined {
  const name = `${SESSION_PLATFORM[platform]}-session.json`;
  const postingDir = getSessionsDir(postingSessionsDir);
  const readerDir = getReaderSessionsDir(postingSessionsDir);
  const readerPath = path.join(readerDir, name);
  if (fs.existsSync(readerPath)) {
    return readerPath;
  }
  const postingPath = path.join(postingDir, name);
  if (fs.existsSync(postingPath)) {
    if (process.env.PRESSHUB_MONITOR_ALLOW_POSTING_SESSION === 'true') {
      WorkerLogger.warn('Social Monitor', `No reader session for ${platform}; using the posting session as allowed by PRESSHUB_MONITOR_ALLOW_POSTING_SESSION.`);
      return postingPath;
    }
    WorkerLogger.warn('Social Monitor', `No reader session for ${platform} at ${readerPath}; browsing logged out. Set PRESSHUB_MONITOR_ALLOW_POSTING_SESSION=true to use the posting account instead.`);
  }
  return undefined;
}

/** Rejects after `ms`, so a response body that never finishes (a stream) cannot hold a scan. */
export function withTimeout<T>(p: Promise<T>, ms: number): Promise<T> {
  return new Promise<T>((resolve, reject) => {
    const t = setTimeout(() => reject(new Error('timeout')), ms);
    p.then(
      (v) => {
        clearTimeout(t);
        resolve(v);
      },
      (e) => {
        clearTimeout(t);
        reject(e);
      }
    );
  });
}

/**
 * Persistent Chrome user-data directory for a reader platform so cookies,
 * IndexedDB, and device fingerprint survive across scans.
 * If `sessionPath` fell back to the posting sessions directory (via
 * PRESSHUB_MONITOR_ALLOW_POSTING_SESSION), use a separate `-posting-fallback`
 * profile so posting cookies never pollute the dedicated reader profile.
 */
export function resolveReaderProfileDir(platform: 'x' | 'tiktok' | 'facebook', postingSessionsDir?: string, sessionPath?: string): string {
  const readerDir = path.resolve(getReaderSessionsDir(postingSessionsDir));
  const isPostingFallback = Boolean(sessionPath && !path.resolve(sessionPath).startsWith(readerDir + path.sep));
  const suffix = isPostingFallback ? '-posting-fallback' : '';
  const dir = path.join(readerDir, `chrome-profile-${platform}${suffix}`);
  if (!fs.existsSync(dir)) {
    fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
  }
  return dir;
}

/** True when Chrome refused to launch because another process (e.g. login CLI) holds the profile lock. */
export function isProfileInUseError(message: string): boolean {
  return /profile.*in use|ProcessSingleton|SingletonLock|user data directory is already in use/i.test(message || '');
}

/**
 * Optional CDP URL for a dedicated always-open reader Chrome (e.g. on Xvfb :99),
 * checked per-platform (`PRESSHUB_READER_CDP_URL_TIKTOK`) then shared (`PRESSHUB_READER_CDP_URL`).
 */
export function resolveReaderCdpUrl(platform: 'x' | 'tiktok' | 'facebook'): string | undefined {
  const specific = (process.env[`PRESSHUB_READER_CDP_URL_${platform.toUpperCase()}`] || '').trim();
  if (specific) return specific;
  const shared = (process.env.PRESSHUB_READER_CDP_URL || '').trim();
  return shared || undefined;
}

export function isReaderCdpUnreachableError(message: string): boolean {
  return /Reader Chrome at .* is unreachable/i.test(message || '');
}

function sleep(ms: number): Promise<void> {
  return new Promise((r) => setTimeout(r, ms));
}

function jitter(minMs: number, maxMs: number): number {
  return minMs + Math.floor(Math.random() * (maxMs - minMs));
}

/**
 * X timeline GraphQL calls. Since December 2026 the web app calls api.x.com/graphql
 * (not x.com/i/api/graphql) and the List timeline is `ListTimeline`; any query
 * named like a timeline of tweets is matched so the next rename does not blind us.
 */
export const X_TIMELINE_RE = /(?:x\.com\/i\/api|api\.x\.com)\/graphql\/[^/]+\/(\w*(?:Tweets|Timeline|Media)\w*)(?=[?#]|$)/;
/** Server-rendered queries (inside the page HTML) that carry the timeline. */
export const X_SSR_QUERY_RE = /Tweets|Timeline|Media/;
const TIKTOK_LIST_RE = /\/api\/post\/item_list\//;
const FACEBOOK_GRAPHQL_RE = /facebook\.com\/api\/graphql\/?/;
const FACEBOOK_LOGIN_RE = /\/login(\.php)?(\/|\?|$)|\/checkpoint\//;

/** Facebook parser post → monitor post (no video sources: Facebook videos are not downloaded). */
export function fromFacebookPost(p: FacebookPost): ScannedPost {
  return {
    platform: 'facebook',
    id: p.id,
    handle: p.handle,
    author_name: p.author_name,
    url: p.url,
    text: p.text,
    created_at: p.created_at,
    media: p.media,
    metrics: p.metrics,
    ...(p.thumbnail ? { thumbnail: p.thumbnail } : {})
  };
}

/**
 * Keep the Page's own posts from what its feed loaded, labelled with the
 * target's handle. A Page feed also contains the stories it shares and
 * visitor posts: when some posts carry the target's handle, only those are
 * kept; when none do (the Page is listed by vanity name but Facebook gives
 * its numeric id, or the other way round), the posts of the most frequent
 * author are taken as the Page's own.
 */
export function attributeFacebookPosts(posts: ScannedPost[], handle: string): ScannedPost[] {
  const target = handle.toLowerCase();
  let own = posts.filter((p) => p.handle === target);
  if (own.length === 0 && posts.length > 0) {
    const counts = new Map<string, number>();
    for (const p of posts) {
      const key = p.handle || p.author_name;
      if (key) counts.set(key, (counts.get(key) || 0) + 1);
    }
    let best = '';
    let bestCount = 0;
    for (const [k, n] of counts) {
      if (n > bestCount) {
        best = k;
        bestCount = n;
      }
    }
    own = best ? posts.filter((p) => (p.handle || p.author_name) === best) : [];
  }
  return own.map((p) => ({ ...p, handle: target }));
}

/**
 * Facebook has no pinned flag in its JSON, and a featured post at the top of a
 * Page is often old, so one old post never stops the scroll: two do.
 */
export function facebookReachedSince(posts: ScannedPost[], since: string): boolean {
  const floor = Date.parse(since) || 0;
  return posts.filter((p) => Date.parse(p.created_at) <= floor).length >= 2;
}

/**
 * Visit one Facebook Page, read the posts embedded in the first HTML and the
 * GraphQL answers loaded while scrolling, and return the Page's own posts.
 */
async function scanFacebookPage(conn: ChromeConnection, target: ScanTarget, scrolls: number): Promise<ScannedPost[]> {
  const page = await conn.context.newPage();
  const found = new Map<string, ScannedPost>();
  const pending: Promise<void>[] = [];
  const add = (body: string) => {
    for (const p of parseFacebookStories(splitFacebookPayload(body))) {
      if (!found.has(p.id)) found.set(p.id, fromFacebookPost(p));
    }
  };
  page.on('response', (res) => {
    if (!FACEBOOK_GRAPHQL_RE.test(res.url())) return;
    pending.push(
      res
        .text()
        .then(add)
        .catch(() => {})
    );
  });
  const own = () => attributeFacebookPosts(Array.from(found.values()), target.handle);
  try {
    await page.goto(target.url, { waitUntil: 'domcontentloaded', timeout: 45000 });
    if (FACEBOOK_LOGIN_RE.test(page.url())) {
      throw new Error('Facebook asked for a login (reader session missing or expired)');
    }
    await sleep(jitter(4000, 7000));
    // The first posts of a Page come inside the HTML, not from GraphQL.
    const blobs: string[] = await page
      .$$eval('script[type="application/json"]', (els) => els.map((e) => e.textContent || ''))
      .catch(() => [] as string[]);
    for (const b of blobs) {
      if (b.includes('"post_id"')) add(b);
    }
    for (let i = 0; i < scrolls; i++) {
      await Promise.all(pending.splice(0));
      if (facebookReachedSince(own(), target.since)) break;
      await page.mouse.wheel(0, jitter(1800, 3200)).catch(() => {});
      await sleep(jitter(2500, 4500));
    }
    await Promise.all(pending.splice(0));
    if (found.size === 0) {
      if (await hasVisibleChallenge(page, /security check|captcha|confirm (that )?you.?re human/i)) {
        throw new Error('Facebook showed a verification challenge');
      }
    }
  } finally {
    await ensureKeeperTab(conn);
    await page.close().catch(() => {});
  }
  return own().sort((a, b) => Date.parse(b.created_at) - Date.parse(a.created_at));
}

/**
 * Visit one page, scroll a few times and return the posts parsed from its responses.
 */
async function scanPage(
  conn: ChromeConnection,
  url: string,
  platform: 'x' | 'tiktok',
  maxVideoBytes: number,
  stopWhen: (posts: ScannedPost[]) => boolean,
  scrolls: number
): Promise<ScannedPost[]> {
  const page = await conn.context.newPage();
  const found = new Map<string, ScannedPost>();
  const pending: Promise<void>[] = [];
  const handled = new Set<Response>();
  const onResponse = (res: Response) => {
    const u = res.url();
    const match = platform === 'x' ? X_TIMELINE_RE.test(u) : TIKTOK_LIST_RE.test(u);
    if (!match || handled.has(res)) return;
    handled.add(res);
    pending.push(
      withTimeout(res.text(), 10000)
        .then((body) => {
          const json = JSON.parse(body);
          const posts = platform === 'x' ? parseXGraphql(json, maxVideoBytes) : parseTikTokItemList(json, maxVideoBytes);
          for (const p of posts) found.set(p.id, p);
        })
        .catch(() => {})
    );
  };
  // Responses fetched through a service worker are reported on the context, not the page.
  page.on('response', onResponse);
  conn.context.on('response', onResponse);
  try {
    const nav = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 });
    const landed = page.url();
    if (platform === 'x' && /\/i\/flow\/login|\/login/.test(landed)) {
      throw new Error('X asked for a login (reader session missing or expired)');
    }
    if (platform === 'x' && nav) {
      // The first page of posts comes inside the HTML (server-rendered); only later pages are fetched.
      const html = await withTimeout(nav.text(), 15000).catch(() => '');
      for (const p of parseXHtml(html, maxVideoBytes, X_SSR_QUERY_RE)) found.set(p.id, p);
    }
    await sleep(jitter(3500, 6000));
    const collectXDomFallback = async () => {
      if (platform !== 'x') return;
      const rawArticles = (await page.evaluate(() => {
        const doc = (globalThis as any).document;
        if (!doc) return [];
        return Array.from(doc.querySelectorAll('article')).map((a: any) => {
          const statusLink = a.querySelector('a[href*="/status/"]');
          const timeEl = a.querySelector('time');
          const hasVideo = Boolean(a.querySelector('video'));
          const img = a.querySelector('img[src*="pbs.twimg.com/media/"]');
          return {
            href: statusLink ? statusLink.getAttribute('href') || '' : '',
            text: a.innerText || '',
            datetime: timeEl ? timeEl.getAttribute('datetime') : null,
            hasVideo,
            thumbnail: img ? img.getAttribute('src') : null
          };
        });
      }).catch(() => [])) as RawXDomArticle[];
      for (const p of parseXDomArticles(rawArticles)) {
        if (!found.has(p.id)) found.set(p.id, p);
      }
    };

    for (let i = 0; i < scrolls; i++) {
      await Promise.all(pending.splice(0));
      if (found.size === 0) await collectXDomFallback();
      if (stopWhen(Array.from(found.values()))) break;
      if (platform === 'x') await page.keyboard.press('End').catch(() => {});
      await page.mouse.wheel(0, jitter(1800, 3200)).catch(() => {});
      await sleep(jitter(2000, 4000));
      if (platform === 'x' && found.size > 0 && pending.length === 0) {
        await collectXDomFallback();
      }
    }
    await Promise.all(pending.splice(0));
    if (platform === 'x' && found.size === 0) {
      await collectXDomFallback();
    }
    if (platform === 'tiktok' && found.size === 0) {
      if (await hasVisibleChallenge(page, /verify to continue|drag the slider|captcha/i)) {
        throw new Error('TikTok showed a verification challenge');
      }
    }
  } finally {
    conn.context.off('response', onResponse);
    await ensureKeeperTab(conn);
    await page.close().catch(() => {});
  }
  return Array.from(found.values()).sort((a, b) => Date.parse(b.created_at) - Date.parse(a.created_at));
}

/**
 * Stop scrolling once the page shows a post older than what we still need:
 * the account's own `since` on a profile, or the oldest `since` of all X
 * accounts on a List (one busy account must not stop the List early).
 * Pinned posts are often old and sit at the top, so they never count.
 */
export function buildScrollStop(targets: ScanTarget[], fallbackXSinceMs?: number): (list: ScannedPost[], handle?: string) => boolean {
  const sinceOf = new Map<string, number>();
  for (const t of targets) sinceOf.set(`${t.platform}:${t.handle}`, Date.parse(t.since) || 0);
  const xSinces = targets.filter((t) => t.platform === 'x').map((t) => Date.parse(t.since) || 0);
  const xFloor = xSinces.length ? Math.min(...xSinces) : (fallbackXSinceMs ?? 0);
  return (list, handle) =>
    list.some((p) => {
      if (p.pinned) return false;
      const created = Date.parse(p.created_at);
      if (!handle) return p.platform === 'x' && created <= xFloor;
      const since = sinceOf.get(`${p.platform}:${p.handle}`);
      return p.handle === handle && since !== undefined && created <= since;
    });
}

/** Where the next TikTok pass starts (the account that was challenged last time). */
let tiktokCursor = 0;
/** Same for Facebook Pages. */
let facebookCursor = 0;

/** `list` starting at index `start` and wrapping around. */
export function rotate<T>(list: T[], start: number): T[] {
  if (list.length === 0) return list;
  const i = ((start % list.length) + list.length) % list.length;
  return list.slice(i).concat(list.slice(0, i));
}

/**
 * Default scanner using Playwright.
 */
export const browserScan: ScanFn = async (plan: ScanPlan) => {
  const geminiMaxBytes = plan.max_video_mb * 1024 * 1024;
  // Scan with the larger cap so long videos keep their sources for local transcription.
  const maxVideoBytes = Math.max(geminiMaxBytes, (plan.local_max_mb || 0) * 1024 * 1024);
  const posts: ScannedPost[] = [];
  const errors: ScanError[] = [];
  const connections: Partial<Record<MonitorPlatform, ChromeConnection>> = {};

  const getConn = async (platform: MonitorPlatform): Promise<ChromeConnection> => {
    if (!connections[platform]) {
      const storageState = resolveReaderSession(platform);
      const cdpUrl = resolveReaderCdpUrl(platform);
      connections[platform] = await connectOrLaunchChrome({
        skipCdp: !cdpUrl,
        requireCdp: Boolean(cdpUrl),
        cdpUrl,
        userDataDir: resolveReaderProfileDir(platform, undefined, storageState),
        storageState
      });
      // Start on the home page, like a person, before the monitored profiles (TikTok).
      if (await warmUp(connections[platform] as ChromeConnection, platform)) {
        WorkerLogger.info('Social Monitor', `${platform} home page opened before the profiles.`);
      }
    }
    return connections[platform] as ChromeConnection;
  };

  const maxAgeFloor = Date.now() - Math.max(1, plan.max_age_hours) * 3600 * 1000;
  const xListFloor = plan.x_list_since ? (Date.parse(plan.x_list_since) || maxAgeFloor) : maxAgeFloor;
  const sinceOf = new Map<string, number>();
  for (const t of plan.targets) sinceOf.set(`${t.platform}:${t.handle}`, Date.parse(t.since) || 0);
  const keep = (p: ScannedPost) => {
    const since = sinceOf.get(`${p.platform}:${p.handle}`);
    if (since !== undefined) return Date.parse(p.created_at) > since;
    // When an X List is configured, accept posts from any list member newer than the list floor.
    return p.platform === 'x' && Boolean(plan.x_list_url) && Date.parse(p.created_at) > xListFloor;
  };
  const oldestReached = buildScrollStop(plan.targets, xListFloor);

  const xTargets = plan.targets.filter((t) => t.platform === 'x');
  const tiktokTargets = plan.targets.filter((t) => t.platform === 'tiktok');
  const facebookTargets = plan.targets.filter((t) => t.platform === 'facebook');

  // X: one List page when configured (works with or without individual X targets), else each profile.
  if (plan.x_list_url || xTargets.length) {
    const pages = plan.x_list_url ? [{ url: plan.x_list_url, handle: undefined as string | undefined }] : xTargets.map((t) => ({ url: t.url, handle: t.handle }));
    for (const pg of pages) {
      try {
        const conn = await getConn('x');
        const got = await scanPage(conn, pg.url, 'x', maxVideoBytes, (l) => oldestReached(l, pg.handle), pg.handle ? 3 : 8);
        posts.push(...got.filter(keep));
        WorkerLogger.info('Social Monitor', `X ${pg.handle ? '@' + pg.handle : 'list'}: ${got.filter(keep).length} new post(s).`);
      } catch (err: any) {
        errors.push({ platform: 'x', handle: pg.handle, url: pg.url, error: err.message });
        if (isReaderCdpUnreachableError(err.message)) {
          WorkerLogger.warn('Social Monitor', `${err.message}; skipping x for this cycle.`);
          break;
        }
        if (isProfileInUseError(err.message)) {
          WorkerLogger.warn('Social Monitor', `X reader profile is in use (e.g. login CLI open); skipping x for this cycle.`);
          break;
        }
        WorkerLogger.warn('Social Monitor', `X scan failed for ${pg.url}: ${err.message}`);
        if (/login/i.test(err.message)) break;
      }
      await sleep(jitter(5000, 12000));
    }
  }

  const tiktokPaused = tiktokTargets.length ? challengeBackoffUntil('tiktok') : 0;
  if (tiktokPaused) {
    WorkerLogger.info('Social Monitor', `TikTok skipped until ${new Date(tiktokPaused).toISOString()} after a verification challenge (${tiktokTargets.length} account(s)).`);
  }
  // Start where the last scan stopped, so the same account is not always the first visit.
  for (const t of tiktokPaused ? [] : rotate(tiktokTargets, tiktokCursor)) {
    try {
      const conn = await getConn('tiktok');
      const got = await scanPage(conn, t.url, 'tiktok', maxVideoBytes, (l) => oldestReached(l, t.handle), 2);
      posts.push(...got.filter(keep));
      clearChallenge('tiktok');
      WorkerLogger.info('Social Monitor', `TikTok @${t.handle}: ${got.filter(keep).length} new post(s).`);
    } catch (err: any) {
      errors.push({ platform: 'tiktok', handle: t.handle, url: t.url, error: err.message });
      if (isReaderCdpUnreachableError(err.message)) {
        WorkerLogger.warn('Social Monitor', `${err.message}; skipping tiktok for this cycle.`);
        break;
      }
      if (isProfileInUseError(err.message)) {
        WorkerLogger.warn('Social Monitor', `TikTok reader profile is in use (e.g. login CLI open); skipping tiktok for this cycle.`);
        break;
      }
      if (isChallengeError(err.message)) {
        tiktokCursor = tiktokTargets.indexOf(t);
        recordChallenge('tiktok', 'Social Monitor');
        break;
      }
      WorkerLogger.warn('Social Monitor', `TikTok scan failed for @${t.handle}: ${err.message}`);
    }
    await sleep(jitter(5000, 12000));
  }

  // Facebook: one Page at a time, with the same back-off as TikTok after a security check.
  const facebookPaused = facebookTargets.length ? challengeBackoffUntil('facebook') : 0;
  if (facebookPaused) {
    WorkerLogger.info('Social Monitor', `Facebook skipped until ${new Date(facebookPaused).toISOString()} after a verification challenge (${facebookTargets.length} Page(s)).`);
  }
  for (const t of facebookPaused ? [] : rotate(facebookTargets, facebookCursor)) {
    try {
      const conn = await getConn('facebook');
      const got = await scanFacebookPage(conn, t, 3);
      posts.push(...got.filter(keep));
      clearChallenge('facebook');
      WorkerLogger.info('Social Monitor', `Facebook ${t.handle}: ${got.filter(keep).length} new post(s).`);
    } catch (err: any) {
      errors.push({ platform: 'facebook', handle: t.handle, url: t.url, error: err.message });
      if (isReaderCdpUnreachableError(err.message)) {
        WorkerLogger.warn('Social Monitor', `${err.message}; skipping facebook for this cycle.`);
        break;
      }
      if (isProfileInUseError(err.message)) {
        WorkerLogger.warn('Social Monitor', `Facebook reader profile is in use (e.g. login CLI open); skipping facebook for this cycle.`);
        break;
      }
      if (isChallengeError(err.message)) {
        facebookCursor = facebookTargets.indexOf(t);
        recordChallenge('facebook', 'Social Monitor');
        break;
      }
      WorkerLogger.warn('Social Monitor', `Facebook scan failed for ${t.handle}: ${err.message}`);
      if (/login/i.test(err.message)) break;
    }
    await sleep(jitter(6000, 14000));
  }

  const download = async (post: ScannedPost, opts: DownloadOptions = {}) => {
    const conn = connections[post.platform];
    if (!conn || !post.video || post.video.length === 0) return null;
    const cap = opts.maxBytes && opts.maxBytes > 0 ? opts.maxBytes : geminiMaxBytes;
    for (const src of orderVideoSources(post.video, cap, Boolean(opts.smallestFirst))) {
      try {
        const res = await conn.context.request.get(src.url, { headers: src.headers, timeout: 300000 });
        if (!res.ok()) continue;
        const bytes = await res.body();
        if (bytes.length === 0 || bytes.length > cap) continue;
        const type = (res.headers()['content-type'] || 'video/mp4').split(';')[0].trim();
        return { bytes, mime: type.startsWith('video/') ? type : 'video/mp4' };
      } catch (err: any) {
        WorkerLogger.debug('Social Monitor', `Video download failed for ${post.platform}:${post.id}: ${err.message}`);
      }
    }
    return null;
  };

  return {
    posts,
    errors,
    download,
    close: async () => {
      for (const c of Object.values(connections)) {
        await c?.close().catch(() => {});
      }
    }
  };
};
