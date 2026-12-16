import fs from 'fs';
import os from 'os';
import path from 'path';
import { extractXRelayResults, parseXDomArticles, parseXGraphql, parseXHtml, parseXTweet, parseTikTokItemList, rankXVideoVariants, snowflakeToIso, toWirePost, ScannedPost } from '../src/monitor/parsers';
import { SocialMonitor } from '../src/monitor/monitor-client';
import { attributeFacebookPosts, buildScrollStop, facebookReachedSince, fromFacebookPost, isProfileInUseError, isReaderCdpUnreachableError, resolveReaderCdpUrl, resolveReaderProfileDir, resolveReaderSession, ScanPlan, ScanSession, ScanTarget, X_SSR_QUERY_RE, X_TIMELINE_RE } from '../src/monitor/scanner';
import { parseFacebookStories } from '../src/trending/facebook-parser';
import { readXArticles } from '../src/trending/scanner';

const MB = 1024 * 1024;

function xTweet(overrides: any = {}): any {
  const legacy = {
    id_str: '1800000000000000001',
    created_at: 'Wed Nov 11 08:30:00 +0000 2026',
    full_text: 'Νέα ανακοίνωση https://t.co/abc &amp; περισσότερα https://t.co/media',
    entities: {
      urls: [{ url: 'https://t.co/abc', expanded_url: 'https://example.cy/news' }]
    },
    extended_entities: { media: [] as any[] },
    ...overrides.legacy
  };
  if (overrides.media) {
    legacy.extended_entities.media = overrides.media;
  }
  return {
    __typename: 'Tweet',
    rest_id: legacy.id_str,
    core: { user_results: { result: { core: { screen_name: overrides.handle || 'MinistryCY', name: 'Ministry' } } } },
    legacy,
    ...(overrides.note ? { note_tweet: { note_tweet_results: { result: { text: overrides.note } } } } : {})
  };
}

describe('X parsers', () => {
  it('parses a tweet, expands links and drops media links', () => {
    const post = parseXTweet(
      xTweet({ media: [{ type: 'photo', url: 'https://t.co/media' }] }),
      15 * MB
    ) as ScannedPost;
    expect(post).not.toBeNull();
    expect(post.handle).toBe('ministrycy');
    expect(post.url).toBe('https://x.com/MinistryCY/status/1800000000000000001');
    expect(post.text).toBe('Νέα ανακοίνωση https://example.cy/news & περισσότερα');
    expect(post.created_at).toBe('2026-11-11T08:30:00.000Z');
    expect(post.media).toEqual({ type: 'image', duration_sec: 0 });
  });

  it('prefers long-form note text', () => {
    const post = parseXTweet(xTweet({ note: 'Πλήρες κείμενο' }), MB);
    expect(post?.text).toBe('Πλήρες κείμενο');
  });

  it('skips retweets and replies to other accounts, keeps self-replies', () => {
    expect(parseXTweet(xTweet({ legacy: { full_text: 'RT @someone: hi' } }), MB)).toBeNull();
    expect(
      parseXTweet(xTweet({ legacy: { in_reply_to_status_id_str: '1', in_reply_to_screen_name: 'other' } }), MB)
    ).toBeNull();
    expect(
      parseXTweet(xTweet({ legacy: { in_reply_to_status_id_str: '1', in_reply_to_screen_name: 'ministrycy' } }), MB)
    ).not.toBeNull();
  });

  it('ranks video variants within the size cap, best first', () => {
    const ranked = rankXVideoVariants(
      [
        { content_type: 'application/x-mpegURL', url: 'https://v/playlist.m3u8' },
        { content_type: 'video/mp4', bitrate: 256000, url: 'https://v/low.mp4' },
        { content_type: 'video/mp4', bitrate: 2176000, url: 'https://v/high.mp4' },
        { content_type: 'video/mp4', bitrate: 832000, url: 'https://v/mid.mp4' }
      ],
      60,
      10 * MB
    );
    // high ≈ 18 MB (too big), mid ≈ 6.9 MB, low ≈ 2.1 MB
    expect(ranked.map((r) => r.url)).toEqual(['https://v/mid.mp4', 'https://v/low.mp4']);
  });

  it('walks a timeline response, unwraps visibility results and skips quoted tweets', () => {
    const video = xTweet({
      legacy: { id_str: '1800000000000000002' },
      media: [
        {
          type: 'video',
          video_info: { duration_millis: 30000, variants: [{ content_type: 'video/mp4', bitrate: 832000, url: 'https://v/a.mp4' }] }
        }
      ]
    });
    const quoted = xTweet({ legacy: { id_str: '1800000000000000009' }, handle: 'someoneelse' });
    const plain = { ...xTweet(), quoted_status_result: { result: quoted } };
    const json = {
      data: {
        user: {
          result: {
            timeline: {
              timeline: {
                instructions: [
                  {
                    entries: [
                      { content: { itemContent: { tweet_results: { result: plain } } } },
                      { content: { itemContent: { tweet_results: { result: { __typename: 'TweetWithVisibilityResults', tweet: video } } } } }
                    ]
                  }
                ]
              }
            }
          }
        }
      }
    };
    const posts = parseXGraphql(json, 15 * MB);
    expect(posts.map((p) => p.id).sort()).toEqual(['1800000000000000001', '1800000000000000002']);
    const v = posts.find((p) => p.id === '1800000000000000002') as ScannedPost;
    expect(v.media).toEqual({ type: 'video', duration_sec: 30 });
    expect(v.video?.[0].url).toBe('https://v/a.mp4');
    expect(toWirePost(v)).not.toHaveProperty('video');
  });
});

describe('Timeline order, pinned posts and scroll stop', () => {
  const tw = (id: string, created: string, handle = 'MinistryCY') =>
    xTweet({ legacy: { id_str: id, created_at: created }, handle });

  it('keeps the timeline order (newest first) and flags pinned tweets', () => {
    const json = {
      instructions: [
        { type: 'TimelinePinEntry', entry: { entryId: 'tweet-1', content: { itemContent: { tweet_results: { result: tw('1', 'Mon Jan 01 10:00:00 +0000 2024') } } } } },
        {
          type: 'TimelineAddEntries',
          entries: [
            { entryId: 'tweet-3', content: { itemContent: { tweet_results: { result: tw('3', 'Wed Nov 11 10:00:00 +0000 2026') } } } },
            { entryId: 'tweet-2', content: { itemContent: { tweet_results: { result: tw('2', 'Wed Nov 11 09:00:00 +0000 2026') } } } }
          ]
        }
      ]
    };
    const posts = parseXGraphql(json, MB);
    expect(posts.map((p) => p.id)).toEqual(['1', '3', '2']);
    expect(posts[0].pinned).toBe(true);
    expect(posts[1].pinned).toBeUndefined();
    expect(toWirePost(posts[0])).not.toHaveProperty('pinned');
  });

  it('flags pinned TikTok videos', () => {
    const [p] = parseTikTokItemList(
      { itemList: [{ id: '7', createTime: 1700000000, isPinnedItem: true, author: { uniqueId: 'a' }, video: { duration: 5 } }] },
      MB
    );
    expect(p.pinned).toBe(true);
  });

  const targets: ScanTarget[] = [
    { platform: 'x', handle: 'busy', url: 'https://x.com/busy', since: '2026-11-11T09:50:00Z' },
    { platform: 'x', handle: 'quiet', url: 'https://x.com/quiet', since: '2026-11-10T16:00:00Z' }
  ];
  const post = (handle: string, created: string, pinned = false): ScannedPost => ({
    platform: 'x', id: handle + created, handle, author_name: handle, url: '', text: '', created_at: created,
    media: { type: 'none', duration_sec: 0 }, ...(pinned ? { pinned: true } : {})
  });

  it('does not stop a List when only one busy account is caught up', () => {
    const stop = buildScrollStop(targets);
    expect(stop([post('busy', '2026-11-11T09:40:00Z'), post('quiet', '2026-11-11T09:30:00Z')])).toBe(false);
    expect(stop([post('quiet', '2026-11-10T15:00:00Z')])).toBe(true);
  });

  it('ignores pinned posts on a profile', () => {
    const stop = buildScrollStop(targets);
    expect(stop([post('quiet', '2024-01-01T00:00:00Z', true), post('quiet', '2026-11-11T08:00:00Z')], 'quiet')).toBe(false);
    expect(stop([post('quiet', '2026-11-10T12:00:00Z')], 'quiet')).toBe(true);
  });

  it('uses fallbackXSinceMs when no individual X targets exist', () => {
    const fallback = Date.parse('2026-11-10T12:00:00Z');
    const stop = buildScrollStop([], fallback);
    expect(stop([post('anyone', '2026-11-10T13:00:00Z')])).toBe(false);
    expect(stop([post('anyone', '2026-11-10T11:00:00Z')])).toBe(true);
  });
});

describe('TikTok parser', () => {
  it('parses videos and photo posts', () => {
    const posts = parseTikTokItemList(
      {
        itemList: [
          {
            id: '7300000000000000001',
            desc: ' Δηλώσεις για τον προϋπολογισμό ',
            createTime: 1794384000,
            author: { uniqueId: 'PoliticianCY', nickname: 'Politician' },
            video: {
              duration: 42,
              playAddr: 'https://tt/play.mp4',
              bitrateInfo: [
                { Bitrate: 1000000, PlayAddr: { UrlList: ['https://tt/small.mp4'], DataSize: 3 * MB } },
                { Bitrate: 5000000, PlayAddr: { UrlList: ['https://tt/huge.mp4'], DataSize: 40 * MB } }
              ]
            }
          },
          { id: '7300000000000000002', desc: 'photos', createTime: 1794384100, author: { uniqueId: 'politiciancy' }, imagePost: { images: [] } },
          { id: 'bad', createTime: 1 }
        ]
      },
      15 * MB
    );
    expect(posts).toHaveLength(2);
    const [vid, photo] = posts;
    expect(vid.handle).toBe('politiciancy');
    expect(vid.url).toBe('https://www.tiktok.com/@politiciancy/video/7300000000000000001');
    expect(vid.text).toBe('Δηλώσεις για τον προϋπολογισμό');
    expect(vid.media).toEqual({ type: 'video', duration_sec: 42 });
    expect(vid.video?.map((s) => s.url)).toEqual(['https://tt/small.mp4', 'https://tt/play.mp4']);
    expect(vid.video?.[0].headers?.Referer).toBe('https://www.tiktok.com/');
    expect(photo.media.type).toBe('image');
    expect(photo.url).toContain('/photo/');
    expect(photo.video).toBeUndefined();
  });
});

describe('Reader session resolution', () => {
  const envBackup = { ...process.env };
  let dir: string;
  const posting = () => path.join(dir, 'sessions');

  beforeEach(() => {
    dir = fs.mkdtempSync(path.join(os.tmpdir(), 'monitor-sessions-'));
    fs.mkdirSync(path.join(dir, 'sessions'));
    fs.mkdirSync(path.join(dir, 'sessions-reader'));
    delete process.env.PRESSHUB_MONITOR_SESSIONS_DIR;
    delete process.env.PRESSHUB_MONITOR_ALLOW_POSTING_SESSION;
  });

  afterEach(() => {
    process.env = { ...envBackup };
    fs.rmSync(dir, { recursive: true, force: true });
  });

  it('uses the reader session when present, and never the posting one unless allowed', () => {
    fs.writeFileSync(path.join(dir, 'sessions', 'twitter-session.json'), '{}');
    expect(resolveReaderSession('x', posting())).toBeUndefined();

    process.env.PRESSHUB_MONITOR_ALLOW_POSTING_SESSION = 'true';
    expect(resolveReaderSession('x', posting())).toBe(path.join(dir, 'sessions', 'twitter-session.json'));

    fs.writeFileSync(path.join(dir, 'sessions-reader', 'twitter-session.json'), '{}');
    expect(resolveReaderSession('x', posting())).toBe(path.join(dir, 'sessions-reader', 'twitter-session.json'));
    expect(resolveReaderSession('tiktok', posting())).toBeUndefined();

    // Posting fallback uses a separate -posting-fallback profile so posting cookies stay out of the reader profile.
    expect(resolveReaderProfileDir('x', posting(), path.join(dir, 'sessions', 'twitter-session.json'))).toBe(
      path.join(dir, 'sessions-reader', 'chrome-profile-x-posting-fallback')
    );
    expect(resolveReaderProfileDir('x', posting(), path.join(dir, 'sessions-reader', 'twitter-session.json'))).toBe(
      path.join(dir, 'sessions-reader', 'chrome-profile-x')
    );
    expect(isProfileInUseError('browserType.launchPersistentContext: ProcessSingleton: profile is already in use')).toBe(true);
    expect(isProfileInUseError('net::ERR_TIMED_OUT')).toBe(false);
    expect(isReaderCdpUnreachableError('Reader Chrome at http://127.0.0.1:9223 is unreachable')).toBe(true);
    expect(isReaderCdpUnreachableError('timeout')).toBe(false);

    const prevShared = process.env.PRESSHUB_READER_CDP_URL;
    const prevTiktok = process.env.PRESSHUB_READER_CDP_URL_TIKTOK;
    try {
      delete process.env.PRESSHUB_READER_CDP_URL;
      delete process.env.PRESSHUB_READER_CDP_URL_TIKTOK;
      expect(resolveReaderCdpUrl('tiktok')).toBeUndefined();

      process.env.PRESSHUB_READER_CDP_URL = 'http://127.0.0.1:9223';
      expect(resolveReaderCdpUrl('tiktok')).toBe('http://127.0.0.1:9223');
      expect(resolveReaderCdpUrl('facebook')).toBe('http://127.0.0.1:9223');

      process.env.PRESSHUB_READER_CDP_URL_TIKTOK = 'http://127.0.0.1:9224';
      expect(resolveReaderCdpUrl('tiktok')).toBe('http://127.0.0.1:9224');
      expect(resolveReaderCdpUrl('facebook')).toBe('http://127.0.0.1:9223');
    } finally {
      if (prevShared === undefined) delete process.env.PRESSHUB_READER_CDP_URL;
      else process.env.PRESSHUB_READER_CDP_URL = prevShared;
      if (prevTiktok === undefined) delete process.env.PRESSHUB_READER_CDP_URL_TIKTOK;
      else process.env.PRESSHUB_READER_CDP_URL_TIKTOK = prevTiktok;
    }
  });
});

describe('SocialMonitor client', () => {
  const plan: ScanPlan = {
    enabled: true,
    due: true,
    targets: [{ platform: 'tiktok', handle: 'politiciancy', url: 'https://www.tiktok.com/@politiciancy', since: '2026-11-10T00:00:00Z' }],
    max_posts_per_account: 10,
    max_age_hours: 24,
    transcribe_videos: true,
    max_video_seconds: 180,
    max_video_mb: 15
  };
  const post: ScannedPost = {
    platform: 'tiktok',
    id: '7300000000000000001',
    handle: 'politiciancy',
    author_name: 'Politician',
    url: 'https://www.tiktok.com/@politiciancy/video/7300000000000000001',
    text: 'hello',
    created_at: '2026-11-11T08:00:00.000Z',
    media: { type: 'video', duration_sec: 42 },
    video: [{ url: 'https://tt/small.mp4', estimatedBytes: 100 }]
  };

  function makeFetch(planBody: any, postsBody: any) {
    const calls: { url: string; init: any }[] = [];
    const fn = jest.fn(async (url: string, init: any = {}) => {
      calls.push({ url, init });
      if (url.includes('/monitor/targets')) return { ok: true, status: 200, json: async () => planBody } as any;
      if (url.includes('/monitor/posts')) return { ok: true, status: 200, json: async () => postsBody } as any;
      if (url.includes('/monitor/media')) return { ok: true, status: 200, json: async () => ({}) } as any;
      return { ok: false, status: 404, json: async () => ({}) } as any;
    });
    return { fn, calls };
  }

  it('scans, sends posts without video URLs and uploads requested videos', async () => {
    const { fn, calls } = makeFetch(plan, { accepted: 1, wants_media: ['tiktok_7300000000000000001'] });
    const closed = jest.fn(async () => {});
    const session: ScanSession = {
      posts: [post],
      errors: [{ platform: 'x', url: 'https://x.com/i/lists/1', error: 'boom' }],
      download: jest.fn(async () => ({ bytes: Buffer.from('mp4data'), mime: 'video/mp4' })),
      close: closed
    };
    const scanFn = jest.fn(async () => session);
    const monitor = new SocialMonitor({ wpUrl: 'https://site.test/', workerSecret: 's3cret', fetchFn: fn as any, scanFn });

    const result = await monitor.runOnce();

    expect(result).toEqual({ ran: true, scanned: 1, accepted: 1, media_uploaded: 1, errors: 1 });
    expect(scanFn).toHaveBeenCalledWith(plan);
    expect(calls[0].url).toBe('https://site.test/wp-json/presshub-social/v1/monitor/targets');
    expect(calls[0].init.headers['X-PressHub-Secret']).toBe('s3cret');
    const sent = JSON.parse(calls[1].init.body);
    expect(sent.posts[0]).not.toHaveProperty('video');
    expect(sent.errors).toHaveLength(1);
    expect(calls[2].url).toBe(
      'https://site.test/wp-json/presshub-social/v1/monitor/media?id=tiktok_7300000000000000001&mime=video%2Fmp4'
    );
    expect(calls[2].init.headers['Content-Type']).toBe('video/mp4');
    expect(closed).toHaveBeenCalled();
  });

  it('tells WordPress when a requested video cannot be downloaded', async () => {
    const { fn, calls } = makeFetch(plan, { accepted: 1, wants_media: ['tiktok_7300000000000000001'] });
    const monitor = new SocialMonitor({
      wpUrl: 'https://site.test',
      workerSecret: 's',
      fetchFn: fn as any,
      scanFn: async () => ({ posts: [post], errors: [], download: async () => null, close: async () => {} })
    });
    const result = await monitor.runOnce();
    expect(result.media_uploaded).toBe(0);
    expect(calls[2].url).toBe('https://site.test/wp-json/presshub-social/v1/monitor/media?id=tiktok_7300000000000000001&failed=download');
  });

  it('runs a list-only plan when targets is empty and x_list_url is set', async () => {
    const listPlan: ScanPlan = { ...plan, targets: [], x_list_url: 'https://x.com/i/lists/1' };
    const xPost: ScannedPost = {
      platform: 'x',
      id: '1880000000000000001',
      handle: 'listmember',
      author_name: 'List Member',
      url: 'https://x.com/listmember/status/1880000000000000001',
      text: 'List post',
      created_at: '2026-11-11T08:00:00.000Z',
      media: { type: 'none', duration_sec: 0 }
    };
    const { fn, calls } = makeFetch(listPlan, { accepted: 1, wants_media: [] });
    const scanFn = jest.fn(async () => ({ posts: [xPost], errors: [], download: async () => null, close: async () => {} }));
    const monitor = new SocialMonitor({ wpUrl: 'https://site.test', workerSecret: 's', fetchFn: fn as any, scanFn: scanFn as any });
    const result = await monitor.runOnce();
    expect(result.ran).toBe(true);
    expect(result.accepted).toBe(1);
    expect(scanFn).toHaveBeenCalledTimes(1);
    expect(calls).toHaveLength(2);
  });

  it('does not open a browser when no scan is due', async () => {
    const { fn, calls } = makeFetch({ ...plan, due: false }, {});
    const scanFn = jest.fn();
    const monitor = new SocialMonitor({ wpUrl: 'https://site.test', workerSecret: 's', fetchFn: fn as any, scanFn: scanFn as any });
    expect((await monitor.runOnce()).ran).toBe(false);
    expect(scanFn).not.toHaveBeenCalled();
    expect(calls).toHaveLength(1);
  });

  it('stays quiet when the WordPress side is not installed', async () => {
    const fn = jest.fn(async () => ({ ok: false, status: 404, json: async () => ({}) }) as any);
    const scanFn = jest.fn();
    const monitor = new SocialMonitor({ wpUrl: 'https://site.test', workerSecret: 's', fetchFn: fn as any, scanFn: scanFn as any });
    expect((await monitor.runOnce()).ran).toBe(false);
    expect(scanFn).not.toHaveBeenCalled();
  });

  it('skips video uploads when transcription is off and still closes the browser on failure', async () => {
    const { fn, calls } = makeFetch({ ...plan, transcribe_videos: false }, { accepted: 1, wants_media: ['tiktok_7300000000000000001'] });
    const closed = jest.fn(async () => {});
    const download = jest.fn();
    const monitor = new SocialMonitor({
      wpUrl: 'https://site.test',
      workerSecret: 's',
      fetchFn: fn as any,
      scanFn: async () => ({ posts: [post], errors: [], download: download as any, close: closed })
    });
    const result = await monitor.runOnce();
    expect(result.media_uploaded).toBe(0);
    expect(download).not.toHaveBeenCalled();
    expect(calls.some((c) => c.url.includes('failed='))).toBe(false);
    expect(calls.some((c) => c.url.includes('/monitor/media'))).toBe(false);
    expect(closed).toHaveBeenCalled();
  });
});


describe('Facebook Pages', () => {
  const nowSec = Math.floor(Date.now() / 1000);
  function story(id: string, actor: { name: string; url: string }, created = nowSec - 3600, text = 'Ανακοίνωση του Δήμου') {
    return {
      __typename: 'Story',
      post_id: id,
      comet_sections: {
        content: { story: { message: { text }, actors: [{ __typename: 'Page', name: actor.name, url: actor.url }] } },
        context_layout: { story: { comet_sections: { metadata: [{ story: { creation_time: created, url: `https://www.facebook.com/x/posts/pfbid0${id}?__cft__[0]=abc` } }] } } }
      }
    };
  }
  const page = { name: 'Δήμος Λευκωσίας', url: 'https://www.facebook.com/nicosiamunicipality' };
  const other = { name: 'Philenews', url: 'https://www.facebook.com/philenews' };

  it('turns parsed stories into monitor posts without video sources', () => {
    const [fb] = parseFacebookStories([story('1234567890', page)]);
    const p = fromFacebookPost(fb);
    expect(p.platform).toBe('facebook');
    expect(p.handle).toBe('nicosiamunicipality');
    expect(p.video).toBeUndefined();
    expect(toWirePost(p)).not.toHaveProperty('metrics');
  });

  it("keeps only the Page's own posts and drops shared or visitor posts", () => {
    const posts = parseFacebookStories([story('1111111111', page), story('2222222222', other), story('3333333333', page)]).map(fromFacebookPost);
    const own = attributeFacebookPosts(posts, 'NicosiaMunicipality');
    expect(own.map((p) => p.id).sort()).toEqual(['1111111111', '3333333333']);
    expect(own.every((p) => p.handle === 'nicosiamunicipality')).toBe(true);
  });

  it('falls back to the most frequent author when the handle form differs', () => {
    const byId = { name: 'Δήμος', url: 'https://www.facebook.com/profile.php?id=100064123456789' };
    const posts = parseFacebookStories([story('1111111111', byId), story('2222222222', other), story('3333333333', byId)]).map(fromFacebookPost);
    const own = attributeFacebookPosts(posts, 'dimos.page');
    expect(own.map((p) => p.id).sort()).toEqual(['1111111111', '3333333333']);
    expect(own[0].handle).toBe('dimos.page');
    expect(attributeFacebookPosts([], 'dimos.page')).toEqual([]);
  });

  it('needs two old posts before it stops scrolling (a featured post is often old)', () => {
    const since = new Date((nowSec - 7200) * 1000).toISOString();
    const mk = (id: string, ageSec: number) => fromFacebookPost(parseFacebookStories([story(id, page, nowSec - ageSec)])[0]);
    expect(facebookReachedSince([mk('1000000001', 86400 * 30), mk('1000000002', 600)], since)).toBe(false);
    expect(facebookReachedSince([mk('1000000001', 86400 * 30), mk('1000000002', 600), mk('1000000003', 9000)], since)).toBe(true);
  });

  it('uses the Facebook reader session', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'fb-reader-'));
    const posting = path.join(dir, 'sessions');
    const reader = path.join(dir, 'sessions-reader');
    fs.mkdirSync(posting);
    fs.mkdirSync(reader);
    const prev = process.env.PRESSHUB_MONITOR_SESSIONS_DIR;
    process.env.PRESSHUB_MONITOR_SESSIONS_DIR = reader;
    try {
      fs.writeFileSync(path.join(reader, 'facebook-session.json'), '{}');
      expect(resolveReaderSession('facebook', posting)).toBe(path.join(reader, 'facebook-session.json'));
      expect(resolveReaderProfileDir('tiktok', posting)).toBe(path.join(reader, 'chrome-profile-tiktok'));
    } finally {
      if (prev === undefined) delete process.env.PRESSHUB_MONITOR_SESSIONS_DIR;
      else process.env.PRESSHUB_MONITOR_SESSIONS_DIR = prev;
      fs.rmSync(dir, { recursive: true, force: true });
    }
  });
});

describe('X web app of December 2026 (api.x.com, server-rendered first page)', () => {
  // Shape as captured from x.com on 2026-12-02: text/date in `details`, numbers in
  // `counts`, typed media in `media_entities2`, links in `url_entities`, replies in
  // `reply_to_*_results`, reposts in `legacy.retweeted_status_results`, entries `entry_id`.
  function newTweet(id: string, extra: any = {}): any {
    return {
      __typename: 'Tweet',
      rest_id: id,
      core: { user_results: { result: { __typename: 'User', core: { name: 'Fidias', screen_name: extra.handle || 'FidiasCyprus' } } } },
      counts: { bookmark_count: 6, favorite_count: 15, quote_count: 1, reply_count: 2, retweet_count: 3 },
      details: {
        created_at_ms: 1796172361000,
        display_text_range: extra.range || [0, 45],
        full_text: extra.text || 'Νέο επεισόδιο https://t.co/link για την Κύπρο https://t.co/vid'
      },
      legacy: { conversation_id_str: id, entities: { media: [{ expanded_url: `https://x.com/FidiasCyprus/status/${id}/video/1` }] }, lang: 'el', ...extra.legacy },
      media_entities2: extra.media ?? [
        {
          __typename: 'ApiMediaEntity',
          type: 'video',
          media_url_https: 'https://pbs.twimg.com/amplify_video_thumb/1/img/a.jpg',
          video_info: { duration_millis: 106166, variants: [{ bitrate: 632000, content_type: 'video/mp4', url: 'https://video.twimg.com/a.mp4' }] }
        }
      ],
      url_entities: [{ __typename: 'UrlsEntity', url: 'https://t.co/link', expanded_url: 'https://example.cy/ep' }],
      views: { count: '7496' },
      ...extra.top
    };
  }

  function timeline(tweets: any[]): any {
    return {
      data: {
        list_by_rest_id_v2: {
          tweets_timeline: {
            timeline: {
              instructions: [
                {
                  __typename: 'TimelineAddEntries',
                  entries: tweets.map((t) => ({ entry_id: `tweet-${t.rest_id}`, content: { __typename: 'TimelineTimelineItem', content: { tweet_results: { result: t } } } }))
                }
              ]
            }
          }
        }
      }
    };
  }

  it('reads text, date, counts, links and video from the new tweet shape', () => {
    const post = parseXTweet(newTweet('2127924727301779816'), 15 * MB) as ScannedPost;
    expect(post.url).toBe('https://x.com/FidiasCyprus/status/2127924727301779816');
    expect(post.text).toBe('Νέο επεισόδιο https://example.cy/ep για την Κύπρο');
    expect(post.created_at).toBe(new Date(1796172361000).toISOString());
    expect(post.media).toEqual({ type: 'video', duration_sec: 106 });
    expect(post.video?.[0].url).toBe('https://video.twimg.com/a.mp4');
    expect(post.thumbnail).toBe('https://pbs.twimg.com/amplify_video_thumb/1/img/a.jpg');
    expect(post.metrics).toEqual({ likes: 15, comments: 2, shares: 4, views: 7496 });
  });

  it('skips reposts and replies to other accounts in the new shape, and does not walk into them', () => {
    const original = newTweet('2127914305488289959', { handle: 'saylor' });
    const repost = newTweet('2127924727301779817', {
      text: 'RT @saylor: Warren…',
      legacy: { retweeted_status_results: { rest_id: original.rest_id, result: original } }
    });
    const reply = newTweet('2127924727301779818', {
      top: {
        reply_to_results: { rest_id: '1' },
        reply_to_user_results: { rest_id: '2', result: { __typename: 'User', core: { screen_name: 'Christys313' } } }
      }
    });
    const selfReply = newTweet('2127924727301779819', {
      top: { reply_to_results: { rest_id: '1' }, reply_to_user_results: { result: { core: { screen_name: 'fidiascyprus' } } } }
    });
    const ids = parseXGraphql(timeline([repost, reply, selfReply]), MB).map((p) => p.id);
    expect(ids).toEqual(['2127924727301779819']);
  });

  it('reads the posts the server rendered into the page HTML', () => {
    const value = JSON.stringify(timeline([newTweet('2127924727301779816'), newTweet('2127924727301779815', { media: [] })]));
    const side = JSON.stringify({ data: { viewer: { id: 'x' } } });
    const js = (s: string) => JSON.stringify(s); // a JS string literal, as X writes it
    const html =
      '<script>(function(){$R[18]={kind:0,requestId:0,key:"kM{\\"a\\":1}",name:"viewerQuery"},' +
      `$R[20]={kind:1,requestId:0,key:"kM{\\"a\\":1}",result:$R[21]={kind:"Result.Ok",value:${js(side)}}},` +
      '$R[24]={kind:0,requestId:7,key:"qT{\\"listId\\":\\"1\\"}",name:"ListTimeline"},' +
      `$R[25]={kind:1,requestId:7,key:"qT{\\"listId\\":\\"1\\"}",result:$R[26]={kind:"Result.Ok",value:${js(value)}}}})()</script>`;
    const results = extractXRelayResults(html);
    expect(results.map((r) => r.name)).toEqual(['viewerQuery', 'ListTimeline']);
    const posts = parseXHtml(html, 15 * MB, X_SSR_QUERY_RE);
    expect(posts.map((p) => p.id)).toEqual(['2127924727301779816', '2127924727301779815']);
    expect(posts[1].media.type).toBe('none');
    // A renamed query still yields its posts.
    expect(parseXHtml(html, 15 * MB, /NoSuchQuery/).length).toBe(2);
    expect(parseXHtml('<html>no data</html>', MB, X_SSR_QUERY_RE)).toEqual([]);
  });

  it('matches timeline calls on api.x.com and the old x.com/i/api host, but not side panels', () => {
    expect(X_TIMELINE_RE.test('https://api.x.com/graphql/95qfzEuJewIZvBa6vlClCg/ListTimeline?variables=%7B%7D')).toBe(true);
    expect(X_TIMELINE_RE.test('https://x.com/i/api/graphql/abc/ListLatestTweetsTimeline?variables=1')).toBe(true);
    expect(X_TIMELINE_RE.test('https://x.com/i/api/graphql/abc/UserTweets')).toBe(true);
    expect(X_TIMELINE_RE.test('https://api.x.com/graphql/y4F/exploreSidebarQuery')).toBe(false);
    expect(X_TIMELINE_RE.test('https://api.x.com/graphql/a_7/whoToFollowListQuery?x=1')).toBe(false);
    expect(X_TIMELINE_RE.test('https://api.x.com/1.1/flow/timeline.json')).toBe(false);
  });

  it('extracts tweets from readXArticles() output, preserving pinned flag and dropping replies', () => {
    const iso = snowflakeToIso('2133300499449327769');
    expect(iso).toMatch(/^202\d-\d{2}-\d{2}T/);

    const posts = parseXDomArticles([
      {
        href: '/Theodoros1958/status/2133300499449327769',
        name: 'Theodoros Theodorou',
        text: 'Όταν αποκαλυφθήκαν τα μηνύματα από τον Μακάριο Δρουσιώτη — 2027',
        datetime: '',
        image: ''
      },
      {
        href: '/Christodulides/status/2133292484914565124',
        name: 'NikosChristodoulides',
        text: 'Pinned tweet from last year',
        datetime: '2025-01-01T00:00:00.000Z',
        image: 'https://pbs.twimg.com/media/sample.jpg',
        pinned: true
      },
      {
        href: '/Someone/status/2133292484914565999',
        name: 'Someone',
        text: 'Reply to another user',
        datetime: '2026-12-16T20:15:00.000Z',
        isReply: true
      }
    ]);

    expect(posts).toHaveLength(2);
    expect(posts[0]).toMatchObject({
      platform: 'x',
      id: '2133300499449327769',
      handle: 'theodoros1958',
      author_name: 'Theodoros Theodorou',
      url: 'https://x.com/Theodoros1958/status/2133300499449327769',
      text: 'Όταν αποκαλυφθήκαν τα μηνύματα από τον Μακάριο Δρουσιώτη — 2027',
      created_at: iso,
      media: { type: 'none', duration_sec: 0 }
    });
    expect(posts[1]).toMatchObject({
      id: '2133292484914565124',
      handle: 'christodulides',
      pinned: true,
      created_at: '2025-01-01T00:00:00.000Z',
      media: { type: 'image', duration_sec: 0 },
      thumbnail: 'https://pbs.twimg.com/media/sample.jpg'
    });
  });

  it('readXArticles skips reposts and nested quote articles, flags pinned posts and replies', () => {
    const makeArticle = (opts: {
      nested?: boolean;
      socialText?: string;
      repostIcon?: boolean;
      href: string;
      name: string;
      text: string;
      replyBanner?: string;
    }) => {
      const a: any = {
        parentElement: opts.nested ? { closest: (s: string) => (s === 'article' ? {} : null) } : { closest: () => null },
        querySelector: (sel: string) => {
          if (sel === '[data-testid="socialContext"]' && opts.socialText) return { textContent: opts.socialText };
          if (sel.includes('icon-repost-fill') && opts.repostIcon) return {};
          if (sel.includes('icon-pin')) return null;
          if (sel === 'a[href*="/status/"] time') return null;
          if (sel === '[data-testid="tweetText"]') return { innerText: opts.text, contains: () => false };
          if (sel === '[data-testid="User-Name"] span') return { textContent: opts.name };
          return null;
        },
        querySelectorAll: (sel: string) => {
          if (sel === 'a[href*="/status/"]') {
            return [{ closest: () => a, getAttribute: () => opts.href }];
          }
          if (sel === 'div, span' && opts.replyBanner) {
            return [{ closest: () => a, textContent: opts.replyBanner }];
          }
          return [];
        }
      };
      return a;
    };

    const articles = [
      makeArticle({ href: '/member/status/2133300499449327769', name: 'Member', text: 'Original list post' }),
      makeArticle({ nested: true, href: '/outsider/status/2133300499449327000', name: 'Quoted', text: 'Nested quote' }),
      makeArticle({ socialText: 'Member reposted', href: '/outsider/status/2133300499449327001', name: 'Outsider', text: 'Reposted' }),
      makeArticle({ repostIcon: true, href: '/outsider/status/2133300499449327002', name: 'Outsider2', text: 'Reposted icon' }),
      makeArticle({ socialText: 'Pinned', href: '/member/status/2133300499449327003', name: 'Member', text: 'Pinned post' }),
      makeArticle({ href: '/member/status/2133300499449327004', name: 'Member', text: 'Reply', replyBanner: 'Replying to @other' })
    ];

    const prevDoc = (globalThis as any).document;
    (globalThis as any).document = { querySelectorAll: () => articles };
    try {
      const shown = readXArticles();
      expect(shown.map((s) => s.href)).toEqual([
        '/member/status/2133300499449327769',
        '/member/status/2133300499449327003',
        '/member/status/2133300499449327004'
      ]);
      expect(shown[1].pinned).toBe(true);
      expect(shown[2].isReply).toBe(true);

      const posts = parseXDomArticles(shown);
      expect(posts.map((p) => p.id)).toEqual(['2133300499449327769', '2133300499449327003']);
      expect(posts[1].pinned).toBe(true);
    } finally {
      (globalThis as any).document = prevDoc;
    }
  });
});
