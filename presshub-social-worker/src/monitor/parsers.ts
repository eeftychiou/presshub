/**
 * Pure parsers for the JSON that X and TikTok web pages load in the background.
 *
 * Reading these responses (instead of the rendered page) keeps working through
 * layout redesigns. The X walker looks for any object shaped like a Tweet, so
 * it does not depend on the exact timeline nesting.
 */

export type MonitorPlatform = 'x' | 'tiktok' | 'facebook';

export interface VideoSource {
  /** Direct media URL to download. */
  url: string;
  /** Estimated size in bytes (0 when unknown). */
  estimatedBytes: number;
  /** Extra request headers needed for the download (e.g. Referer). */
  headers?: Record<string, string>;
}

export interface ScannedPost {
  platform: MonitorPlatform;
  id: string;
  handle: string;
  author_name: string;
  url: string;
  text: string;
  /** ISO 8601. */
  created_at: string;
  media: { type: 'video' | 'image' | 'none'; duration_sec: number };
  /** Not sent to WordPress; used for the download step. */
  video?: VideoSource[];
  /** Pinned to the top of the profile (often old). Not sent to WordPress. */
  pinned?: boolean;
  /** Engagement counts as shown when the post was read (used by the trending roundup). */
  metrics?: PostMetrics;
  /** Image of the post (photo or video cover), https; used by the trending roundup. */
  thumbnail?: string;
}

function httpsUrl(v: any): string | undefined {
  return typeof v === 'string' && /^https:\/\//.test(v) ? v : undefined;
}

export interface PostMetrics {
  likes: number;
  comments: number;
  shares: number;
  views: number;
}

/** Count from a number or a numeric string ("1234"); 0 otherwise. */
export function toCount(v: any): number {
  const n = typeof v === 'string' ? Number(v.replace(/[,\s]/g, '')) : Number(v);
  return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0;
}

export interface XVideoVariant {
  bitrate?: number;
  content_type?: string;
  url?: string;
}

/**
 * Order X mp4 variants for download: the highest quality whose estimated size
 * fits the cap first, then smaller ones as fallbacks. Variants that are
 * clearly too big are dropped.
 */
export function rankXVideoVariants(variants: XVideoVariant[], durationSec: number, maxBytes: number): VideoSource[] {
  const mp4 = (variants || [])
    .filter((v) => v && v.url && (v.content_type || '').toLowerCase() === 'video/mp4')
    .map((v) => ({
      url: String(v.url),
      bitrate: typeof v.bitrate === 'number' ? v.bitrate : 0,
      estimatedBytes: Math.round(((typeof v.bitrate === 'number' ? v.bitrate : 0) / 8) * Math.max(1, durationSec) * 1.1)
    }));
  const fitting = mp4.filter((v) => v.estimatedBytes <= maxBytes).sort((a, b) => b.bitrate - a.bitrate);
  return fitting.map((v) => ({ url: v.url, estimatedBytes: v.estimatedBytes }));
}

function xUser(tweet: any): { handle: string; name: string } {
  const u = tweet?.core?.user_results?.result || {};
  const handle = String(u?.core?.screen_name || u?.legacy?.screen_name || '');
  const name = String(u?.core?.name || u?.legacy?.name || handle);
  return { handle, name };
}

function expandXText(legacy: any, noteText?: string): string {
  let text = String(noteText || legacy?.full_text || '');
  const urls: any[] = legacy?.entities?.urls || [];
  for (const u of urls) {
    if (u?.url && u?.expanded_url) {
      text = text.split(String(u.url)).join(String(u.expanded_url));
    }
  }
  const media: any[] = legacy?.extended_entities?.media || legacy?.entities?.media || [];
  for (const m of media) {
    if (m?.url) {
      text = text.split(String(m.url)).join('');
    }
  }
  return text
    .replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .trim();
}

/**
 * Parse one X tweet object (the `result` of a tweet_results entry).
 * Returns null for retweets and for replies to other accounts.
 */
export function parseXTweet(node: any, maxVideoBytes: number): ScannedPost | null {
  const tweet = node?.__typename === 'TweetWithVisibilityResults' ? node.tweet : node;
  // X's newer schema (SearchByRawQuery, late 2026) moves the text and date to
  // `details`, the numbers to `counts`, and leaves only a thin `legacy` (media,
  // conversation id). Older responses keep everything in `legacy`.
  const legacy = tweet?.legacy || {};
  const details = tweet?.details || {};
  const counts = tweet?.counts || {};
  const id = String(legacy.id_str || tweet?.rest_id || '');
  if (!tweet?.legacy && !tweet?.details) {
    return null;
  }
  if (!/^\d+$/.test(id)) {
    return null;
  }
  const { handle, name } = xUser(tweet);
  if (!handle) {
    return null;
  }
  let fullText = String(details.full_text ?? legacy.full_text ?? '');
  if (legacy.retweeted_status_result || legacy.retweeted_status_results || tweet?.retweeted_status_result || /^RT @/.test(fullText)) {
    return null;
  }
  const replyTo = String(
    legacy.in_reply_to_screen_name || details.in_reply_to_screen_name || tweet?.reply_to_user_results?.result?.core?.screen_name || ''
  );
  const replyId = legacy.in_reply_to_status_id_str || details.in_reply_to_status_id_str || tweet?.reply_to_results?.rest_id;
  if (replyId && replyTo.toLowerCase() !== handle.toLowerCase()) {
    return null;
  }

  const created = details.created_at_ms ? new Date(Number(details.created_at_ms)) : new Date(String(legacy.created_at || ''));
  if (isNaN(created.getTime())) {
    return null;
  }

  const noteText = tweet?.note_tweet?.note_tweet_results?.result?.text ?? tweet?.note_tweet_results?.result?.text;
  // The December 2026 web app puts typed media in `media_entities2` and leaves
  // `legacy.entities.media` with only links, so take the first list whose items say their type.
  const mediaLists = [tweet?.media_entities2, tweet?.media_entities, legacy?.extended_entities?.media, legacy?.entities?.media, details?.media_entities];
  const media: any[] = mediaLists.find((l) => Array.isArray(l) && l.some((m: any) => m?.type)) || [];
  const videoMedia = media.find((m) => m?.type === 'video' || m?.type === 'animated_gif');
  let mediaInfo: ScannedPost['media'] = { type: 'none', duration_sec: 0 };
  let video: VideoSource[] | undefined;
  if (videoMedia) {
    const durationSec = Math.round(Number(videoMedia?.video_info?.duration_millis || 0) / 1000);
    mediaInfo = { type: 'video', duration_sec: durationSec };
    video = rankXVideoVariants(videoMedia?.video_info?.variants || [], durationSec, maxVideoBytes);
  } else if (media.some((m) => m?.type === 'photo')) {
    mediaInfo = { type: 'image', duration_sec: 0 };
  }
  const num = (key: string) => counts[key] ?? legacy[key];
  // The newer schema has no t.co link for the media in its entities; the visible
  // range (code points) leaves out the trailing media link and leading @replies.
  const range = details.display_text_range;
  if (!noteText && Array.isArray(range) && range.length === 2 && tweet?.media_entities2) {
    fullText = Array.from(fullText).slice(Number(range[0]) || 0, Number(range[1]) || undefined).join('');
  }
  const urls = legacy?.entities?.urls || tweet?.url_entities || details?.url_entities || [];

  return {
    platform: 'x',
    id,
    handle: handle.toLowerCase(),
    author_name: name,
    url: `https://x.com/${handle}/status/${id}`,
    text: expandXText({ ...legacy, full_text: fullText, entities: { ...(legacy.entities || {}), urls }, extended_entities: { media } }, noteText),
    created_at: created.toISOString(),
    media: mediaInfo,
    video,
    thumbnail: httpsUrl(media[0]?.media_url_https),
    metrics: {
      likes: toCount(num('favorite_count')),
      comments: toCount(num('reply_count')),
      shares: toCount(num('retweet_count')) + toCount(num('quote_count')),
      views: toCount(tweet?.views?.count ?? counts.view_count)
    }
  };
}

/** Keys that hold another account's tweet (quoted, reposted, replied to): never descended into. */
const SKIP_KEYS = new Set([
  'quoted_status_result',
  'quoted_status_results',
  'quoted_tweet_results',
  'retweeted_status_result',
  'retweeted_status_results',
  'reply_to_results'
]);

/**
 * X's web app (December 2026) renders the first page on the server. The Relay
 * query results travel inside the HTML as
 *   $R[n]={kind:0,requestId:7,key:"…",name:"ListTimeline"}
 *   $R[m]={kind:1,requestId:7,key:"…",result:$R[k]={kind:"Result.Ok",value:"<JSON as a JS string>"}}
 * Returns each result's JSON with the name of its query ('' when unknown).
 */
export function extractXRelayResults(html: string): { name: string; json: any }[] {
  const names = new Map<string, string>();
  const nameRe = /kind:0,requestId:(\d+),key:"(?:[^"\\]|\\.)*",name:"(\w+)"/g;
  let m: RegExpExecArray | null;
  while ((m = nameRe.exec(html || ''))) names.set(m[1], m[2]);
  const out: { name: string; json: any }[] = [];
  const resRe = /kind:1,requestId:(\d+),key:"(?:[^"\\]|\\.)*",result:\$R\[\d+\]=\{kind:"Result\.Ok",value:"/g;
  while ((m = resRe.exec(html || ''))) {
    const start = resRe.lastIndex;
    let i = start;
    while (i < html.length && html[i] !== '"') i += html[i] === '\\' ? 2 : 1;
    resRe.lastIndex = i;
    const raw = html.slice(start, i);
    try {
      let text: string;
      try {
        text = JSON.parse(`"${raw}"`);
      } catch {
        // JS-only escapes (\xNN, \') are not valid JSON.
        text = JSON.parse(`"${raw.replace(/\\x([0-9a-fA-F]{2})/g, '\\u00$1').replace(/\\'/g, "'")}"`);
      }
      out.push({ name: names.get(m[1]) || '', json: JSON.parse(text) });
    } catch {
      // Not JSON: skip this result.
    }
  }
  return out;
}

/**
 * Tweets in a server-rendered X page, from the queries whose name matches `nameFilter`;
 * from all queries when none match (or no filter is given).
 */
export function parseXHtml(html: string, maxVideoBytes: number, nameFilter?: RegExp): ScannedPost[] {
  const results = extractXRelayResults(html);
  const collect = (list: { name: string; json: any }[]) => {
    const out = new Map<string, ScannedPost>();
    for (const r of list) {
      for (const p of parseXGraphql(r.json, maxVideoBytes)) if (!out.has(p.id)) out.set(p.id, p);
    }
    return Array.from(out.values());
  };
  const named = nameFilter ? collect(results.filter((r) => nameFilter.test(r.name))) : [];
  // A renamed query must not blind the scan: fall back to every query on the page.
  return named.length ? named : collect(results);
}

export interface RawXDomArticle {
  href: string;
  text: string;
  datetime?: string | null;
  hasVideo?: boolean;
  thumbnail?: string | null;
}

const TWITTER_SNOWFLAKE_EPOCH = 1288834974657n;

/** Derive exact UTC ISO timestamp from a Twitter/X Snowflake tweet ID. */
export function snowflakeToIso(id: string): string | null {
  if (!/^\d{15,22}$/.test(id)) return null;
  try {
    const ms = Number((BigInt(id) >> 22n) + TWITTER_SNOWFLAKE_EPOCH);
    if (!Number.isFinite(ms) || ms < Number(TWITTER_SNOWFLAKE_EPOCH) || ms > Date.now() + 86_400_000) {
      return null;
    }
    return new Date(ms).toISOString();
  } catch {
    return null;
  }
}

/**
 * Fallback parser for X's React 19 streaming SSR DOM `<article>` cards when
 * neither GraphQL responses nor Relay SSR JSON blocks are present.
 */
export function parseXDomArticles(articles: RawXDomArticle[]): ScannedPost[] {
  const out = new Map<string, ScannedPost>();
  for (const a of articles) {
    const m = (a.href || '').match(/(?:https?:\/\/(?:x|twitter)\.com)?\/([A-Za-z0-9_]+)\/status\/(\d{15,22})/);
    if (!m) continue;
    const rawHandle = m[1];
    const id = m[2];
    if (rawHandle.toLowerCase() === 'i') continue;

    let createdAt: string | null = null;
    if (a.datetime && !Number.isNaN(Date.parse(a.datetime))) {
      createdAt = new Date(a.datetime).toISOString();
    } else {
      createdAt = snowflakeToIso(id);
    }
    if (!createdAt) continue;

    const lines = (a.text || '')
      .split(/\r?\n/)
      .map((l) => l.trim())
      .filter(Boolean);

    let authorName = rawHandle;
    let bodyStart = 0;
    const handleIdx = lines.findIndex((l) => l.toLowerCase() === `@${rawHandle.toLowerCase()}`);
    if (handleIdx >= 0) {
      if (handleIdx > 0 && !/^reposted$/i.test(lines[handleIdx - 1])) {
        authorName = lines[handleIdx - 1];
      }
      bodyStart = handleIdx + 1;
      if (bodyStart < lines.length && (/^\d+[smhd]$/i.test(lines[bodyStart]) || /^[A-Z][a-z]{2}\s+\d+/.test(lines[bodyStart]))) {
        bodyStart++;
      }
    }

    // Strip trailing pure numeric engagement counters (replies / reposts / likes / views).
    let bodyEnd = lines.length;
    while (bodyEnd > bodyStart && /^\d+(?:[.,]\d+)?[KM]?$/i.test(lines[bodyEnd - 1])) {
      bodyEnd--;
    }
    const text = lines.slice(bodyStart, bodyEnd).join('\n').trim();
    if (!text && !a.hasVideo && !a.thumbnail) continue;

    if (!out.has(id)) {
      out.set(id, {
        platform: 'x',
        id,
        handle: rawHandle.toLowerCase(),
        author_name: authorName,
        url: `https://x.com/${rawHandle}/status/${id}`,
        text,
        created_at: createdAt,
        media: {
          type: a.hasVideo ? 'video' : a.thumbnail ? 'image' : 'none',
          duration_sec: 0
        },
        thumbnail: httpsUrl(a.thumbnail)
      });
    }
  }
  return Array.from(out.values());
}

/**
 * Walk any X GraphQL response and collect the tweets in it, in the order the
 * timeline lists them (newest first). Quoted and retweeted tweets are not
 * descended into. Tweets under a pinned entry are flagged `pinned`.
 */
export function parseXGraphql(json: any, maxVideoBytes: number): ScannedPost[] {
  const out = new Map<string, ScannedPost>();
  // Depth-first, children pushed in reverse so they pop in document order.
  const stack: { node: any; pinned: boolean }[] = [{ node: json, pinned: false }];
  let guard = 0;
  while (stack.length && guard++ < 200000) {
    const { node, pinned: parentPinned } = stack.pop() as { node: any; pinned: boolean };
    if (!node || typeof node !== 'object') {
      continue;
    }
    if (Array.isArray(node)) {
      for (let i = node.length - 1; i >= 0; i--) stack.push({ node: node[i], pinned: parentPinned });
      continue;
    }
    const pinned =
      parentPinned ||
      node.type === 'TimelinePinEntry' ||
      /^pinned/i.test(String(node.entryId || node.entry_id || '')) ||
      node.socialContext?.contextType === 'Pin' ||
      node.social_context?.context_type === 'Pin';
    const typename = node.__typename;
    if ((typename === 'Tweet' || typename === 'TweetWithVisibilityResults') && (node.legacy || node.details || node.tweet)) {
      const post = parseXTweet(node, maxVideoBytes);
      if (post && !out.has(post.id)) {
        if (pinned) post.pinned = true;
        out.set(post.id, post);
      }
      continue;
    }
    const entries = Object.entries(node);
    for (let i = entries.length - 1; i >= 0; i--) {
      const [key, value] = entries[i];
      if (SKIP_KEYS.has(key)) continue;
      if (value && typeof value === 'object') stack.push({ node: value, pinned });
    }
  }
  return Array.from(out.values());
}

/**
 * Parse a TikTok /api/post/item_list/ response.
 */
export function parseTikTokItemList(json: any, maxVideoBytes: number): ScannedPost[] {
  // Profile / hashtag pages: itemList. Video search: item_list. General search: data[].item.
  const items: any[] = Array.isArray(json?.itemList)
    ? json.itemList
    : Array.isArray(json?.items)
      ? json.items
      : Array.isArray(json?.item_list)
        ? json.item_list
        : Array.isArray(json?.data)
          ? json.data.map((d: any) => d?.item).filter(Boolean)
          : [];
  const out: ScannedPost[] = [];
  for (const item of items) {
    const id = String(item?.id || '');
    const handle = String(item?.author?.uniqueId || item?.author || '').toLowerCase();
    const createdSec = Number(item?.createTime || 0);
    if (!/^\d+$/.test(id) || !handle || !createdSec) {
      continue;
    }
    const isPhoto = Boolean(item?.imagePost);
    const durationSec = Number(item?.video?.duration || 0);
    const sources: VideoSource[] = [];
    if (!isPhoto) {
      const headers = { Referer: 'https://www.tiktok.com/' };
      const bitrates: any[] = Array.isArray(item?.video?.bitrateInfo) ? item.video.bitrateInfo : [];
      const ranked = bitrates
        .map((b) => ({
          url: b?.PlayAddr?.UrlList?.[0],
          bytes: Number(b?.PlayAddr?.DataSize || 0) || Math.round((Number(b?.Bitrate || 0) / 8) * Math.max(1, durationSec))
        }))
        .filter((b) => b.url && (b.bytes === 0 || b.bytes <= maxVideoBytes))
        .sort((a, b) => b.bytes - a.bytes);
      for (const b of ranked) sources.push({ url: String(b.url), estimatedBytes: b.bytes, headers });
      for (const u of [item?.video?.playAddr, item?.video?.downloadAddr]) {
        if (u && typeof u === 'string' && !sources.some((s) => s.url === u)) {
          sources.push({ url: u, estimatedBytes: 0, headers });
        }
      }
    }
    out.push({
      platform: 'tiktok',
      id,
      handle,
      author_name: String(item?.author?.nickname || handle),
      url: `https://www.tiktok.com/@${handle}/${isPhoto ? 'photo' : 'video'}/${id}`,
      text: String(item?.desc || '').trim(),
      created_at: new Date(createdSec * 1000).toISOString(),
      media: isPhoto ? { type: 'image', duration_sec: 0 } : { type: 'video', duration_sec: Math.round(durationSec) },
      video: isPhoto ? undefined : sources,
      thumbnail: httpsUrl(item?.video?.cover) || httpsUrl(item?.video?.originCover) || httpsUrl(item?.imagePost?.cover?.imageURL?.urlList?.[0]),
      metrics: {
        likes: toCount(item?.statsV2?.diggCount ?? item?.stats?.diggCount),
        comments: toCount(item?.statsV2?.commentCount ?? item?.stats?.commentCount),
        shares: toCount(item?.statsV2?.shareCount ?? item?.stats?.shareCount),
        views: toCount(item?.statsV2?.playCount ?? item?.stats?.playCount)
      },
      ...(item?.isPinnedItem ? { pinned: true } : {})
    });
  }
  return out;
}

/** Strip worker-only fields before sending a post to the Social Monitor. */
export function toWirePost(p: ScannedPost): Omit<ScannedPost, 'video' | 'pinned' | 'metrics' | 'thumbnail'> {
  const { video, pinned, metrics, thumbnail, ...rest } = p;
  return rest;
}
