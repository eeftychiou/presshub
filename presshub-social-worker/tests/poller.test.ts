import fs from 'fs';
import path from 'path';
import { parseEnv, loadEnv, getWorkerConfig } from '../src/config';
import { PressHubPoller, ClaimedJob } from '../src/poller';
import { SessionManager, saveSession } from '../src/automation/session-manager';
import { PostOptions, PostResult } from '../src/automation/posters';

const TEST_DIR = path.resolve(__dirname, 'tmp-poller-test');
const TEST_SESSIONS_DIR = path.join(TEST_DIR, 'sessions');

describe('Pull Mode Poller & .env Loader Suite', () => {
  beforeAll(() => {
    fs.mkdirSync(TEST_SESSIONS_DIR, { recursive: true });
  });

  afterAll(() => {
    try {
      fs.rmSync(TEST_DIR, { recursive: true, force: true });
    } catch {
      // Ignore cleanup error on windows locks
    }
  });

  describe('1. .env File Parser & Config Loader', () => {
    test('parseEnv parses key-value pairs, comments, empty lines, and quotes', () => {
      const sampleEnv = `
        # Comment line
        PRESSHUB_WP_URL=https://presshub.cy
        PRESSHUB_WORKER_SECRET="secret-value-123" # inline comment
        SINGLE_QUOTED='hello world'
        WITH_ESCAPES="line1\\nline2"
        EMPTY_VALUE=
        INVALID_LINE_WITHOUT_EQUALS
      `;

      const parsed = parseEnv(sampleEnv);
      expect(parsed.PRESSHUB_WP_URL).toBe('https://presshub.cy');
      expect(parsed.PRESSHUB_WORKER_SECRET).toBe('secret-value-123');
      expect(parsed.SINGLE_QUOTED).toBe('hello world');
      expect(parsed.WITH_ESCAPES).toBe('line1\nline2');
      expect(parsed.EMPTY_VALUE).toBe('');
      expect(parsed.INVALID_LINE_WITHOUT_EQUALS).toBeUndefined();
    });

    test('loadEnv loads file content into process.env without overwriting existing keys', () => {
      const testEnvFile = path.join(TEST_DIR, '.test.env');
      fs.writeFileSync(
        testEnvFile,
        'TEST_PRE_EXISTING=new-val\nTEST_NEW_KEY=loaded-val\nPRESSHUB_WP_URL=https://presshub.test',
        'utf-8'
      );

      process.env.TEST_PRE_EXISTING = 'original-val';
      delete process.env.TEST_NEW_KEY;

      const loaded = loadEnv(testEnvFile);

      expect(process.env.TEST_PRE_EXISTING).toBe('original-val');
      expect(process.env.TEST_NEW_KEY).toBe('loaded-val');
      expect(loaded.TEST_NEW_KEY).toBe('loaded-val');
      expect(loaded.TEST_PRE_EXISTING).toBeUndefined();

      delete process.env.TEST_PRE_EXISTING;
      delete process.env.TEST_NEW_KEY;
    });

    test('loadEnv safely handles missing file', () => {
      const loaded = loadEnv(path.join(TEST_DIR, 'non-existent.env'));
      expect(loaded).toEqual({});
    });

    test('getWorkerConfig returns default port and interval when not specified', () => {
      const originalPort = process.env.PRESSHUB_WORKER_PORT;
      const originalInterval = process.env.PRESSHUB_POLL_INTERVAL_MS;

      delete process.env.PRESSHUB_WORKER_PORT;
      delete process.env.PRESSHUB_POLL_INTERVAL_MS;

      const config = getWorkerConfig();
      expect(config.port).toBe(3456);
      expect(config.pollIntervalMs).toBe(30000);

      if (originalPort) process.env.PRESSHUB_WORKER_PORT = originalPort;
      if (originalInterval) process.env.PRESSHUB_POLL_INTERVAL_MS = originalInterval;
    });
  });

  describe('2. PressHubPoller Initialization & Validation', () => {
    test('throws if wpUrl or workerSecret is missing', () => {
      expect(() => new PressHubPoller({ wpUrl: '', workerSecret: 'sec' })).toThrow(/wpUrl is required/);
      expect(() => new PressHubPoller({ wpUrl: 'https://presshub.cy', workerSecret: '' })).toThrow(
        /workerSecret is required/
      );
    });

    test('normalizes wpUrl and sets custom pollIntervalMs', () => {
      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy///',
        workerSecret: 'sec-123',
        pollIntervalMs: 15000
      });

      expect(poller.wpUrl).toBe('https://presshub.cy');
      expect(poller.workerSecret).toBe('sec-123');
      expect(poller.pollIntervalMs).toBe(15000);
    });
  });

  describe('3. getSessionStatuses() Platform Checks', () => {
    test('returns boolean status for twitter, tiktok, facebook, instagram', () => {
      // Create a valid session for twitter
      saveSession(
        'twitter',
        {
          cookies: [{ name: 'auth_token', value: 'xyz', expires: Math.floor(Date.now() / 1000) + 3600 }]
        },
        TEST_SESSIONS_DIR
      );

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'secret-key',
        sessionsDir: TEST_SESSIONS_DIR
      });

      const statuses = poller.getSessionStatuses();
      expect(statuses).toHaveProperty('twitter');
      expect(statuses).toHaveProperty('tiktok');
      expect(statuses).toHaveProperty('facebook');
      expect(statuses).toHaveProperty('instagram');

      expect(statuses.twitter).toBe(true);
      expect(statuses.tiktok).toBe(false); // No session file
      expect(statuses.facebook).toBe(false);
      expect(statuses.instagram).toBe(false);
    });
  });

  describe('4. pollOnce() Job Claiming & Execution Flow', () => {
    test('handles non-OK response from claim endpoint', async () => {
      const mockFetch: typeof fetch = jest.fn().mockResolvedValue({
        ok: false,
        status: 500,
        statusText: 'Internal Server Error'
      } as any);

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'secret-key',
        fetchFn: mockFetch
      });

      const stats = await poller.pollOnce();
      expect(stats).toEqual({ claimed: 0, succeeded: 0, failed: 0 });
      expect(mockFetch).toHaveBeenCalledTimes(1);
    });

    test('handles invalid JSON or missing jobs array', async () => {
      const mockFetch: typeof fetch = jest.fn().mockResolvedValue({
        ok: true,
        json: async () => ({ status: 'ok' }) // missing jobs
      } as any);

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'secret-key',
        fetchFn: mockFetch
      });

      const stats = await poller.pollOnce();
      expect(stats).toEqual({ claimed: 0, succeeded: 0, failed: 0 });
    });

    test('successfully processes claimed jobs, generates media, and reports completion', async () => {
      const capturedRequests: Array<{ url: string; options: any }> = [];

      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string, options: any) => {
        capturedRequests.push({ url, options });

        if (url.endsWith('/worker/claim')) {
          const body = JSON.parse(options.body);
          expect(body).toHaveProperty('sessions');
          expect(body.limit).toBe(5);

          return {
            ok: true,
            json: async () => ({
              success: true,
              jobs: [
                {
                  id: 101,
                  platform: 'twitter',
                  post_id: 42,
                  post_title: 'Breaking News',
                  post_copy: 'Latest update on technology breakthroughs.'
                },
                {
                  id: 102,
                  platform: 'tiktok',
                  post_id: 43,
                  post_title: 'TikTok Viral Story',
                  post_copy: 'Check out this awesome story!',
                  specs: {
                    tiktok_video_duration: 12,
                    tiktok_video_width: 1080,
                    tiktok_video_height: 1920
                  }
                },
                {
                  id: 103,
                  platform: 'instagram',
                  post_id: 44,
                  post_title: 'Instagram Photo Story',
                  post_copy: 'Branded photo post copy',
                  site_name: 'PressHub News',
                  specs: {
                    instagram_card_width: 1080,
                    instagram_card_height: 1080
                  }
                }
              ]
            })
          } as any;
        }

        if (url.endsWith('/worker/complete')) {
          return {
            ok: true,
            json: async () => ({ success: true })
          } as any;
        }

        return { ok: false, status: 404 } as any;
      });

      const mockPoster: (options: PostOptions) => Promise<PostResult> = jest.fn().mockImplementation(async (options: PostOptions) => {
        return {
          success: true,
          platform: options.platform,
          externalPostId: `ext-${options.platform}-777`,
          externalPostUrl: `https://${options.platform}.com/post/ext-${options.platform}-777`,
          mediaPath: options.mediaPath
        };
      });

      const mockGenerateCard = jest.fn().mockResolvedValue({
        filePath: '/tmp/generated-card.png',
        width: 1080,
        height: 1080,
        sizeBytes: 12345
      });

      const mockGenerateVideo = jest.fn().mockResolvedValue({
        filePath: '/tmp/generated-video.mp4',
        width: 1080,
        height: 1920,
        duration: 12
      });

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret-token',
        fetchFn: mockFetch,
        posterHandler: mockPoster,
        generateCardFn: mockGenerateCard,
        generateVideoFn: mockGenerateVideo
      });

      const stats = await poller.pollOnce();

      expect(stats.claimed).toBe(3);
      expect(stats.succeeded).toBe(3);
      expect(stats.failed).toBe(0);

      // Verify media generation calls
      expect(mockGenerateVideo).toHaveBeenCalledTimes(1);
      expect(mockGenerateVideo).toHaveBeenCalledWith(
        expect.objectContaining({
          postId: 43,
          title: 'TikTok Viral Story',
          durationSec: 12
        })
      );

      expect(mockGenerateCard).toHaveBeenCalledTimes(1);
      expect(mockGenerateCard).toHaveBeenCalledWith(
        expect.objectContaining({
          postId: 44,
          title: 'Instagram Photo Story',
          siteName: 'PressHub News'
        })
      );

      // Verify poster calls
      expect(mockPoster).toHaveBeenCalledTimes(3);

      // Verify completion reports
      const completeReports = capturedRequests.filter(r => r.url.endsWith('/worker/complete'));
      expect(completeReports).toHaveLength(3);

      const job101Report = JSON.parse(completeReports[0].options.body);
      expect(job101Report.job_id).toBe(101);
      expect(job101Report.status).toBe('published');
      expect(job101Report.external_post_id).toBe('ext-twitter-777');

      const job102Report = JSON.parse(completeReports[1].options.body);
      expect(job102Report.job_id).toBe(102);
      expect(job102Report.status).toBe('published');
      expect(job102Report.external_post_id).toBe('ext-tiktok-777');
    });

    test('handles failure from poster and reports status failed to worker/complete', async () => {
      const capturedReports: any[] = [];

      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string, options: any) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                {
                  id: 201,
                  platform: 'twitter',
                  post_copy: 'Failing tweet'
                }
              ]
            })
          } as any;
        }

        if (url.endsWith('/worker/complete')) {
          capturedReports.push(JSON.parse(options.body));
          return { ok: true, json: async () => ({ success: true }) } as any;
        }

        return { ok: false, status: 404 } as any;
      });

      const mockFailingPoster = jest.fn().mockResolvedValue({
        success: false,
        platform: 'twitter',
        error: 'Twitter rate limit reached (HTTP 429)'
      });

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        fetchFn: mockFetch,
        posterHandler: mockFailingPoster
      });

      const stats = await poller.pollOnce();
      expect(stats.claimed).toBe(1);
      expect(stats.succeeded).toBe(0);
      expect(stats.failed).toBe(1);

      expect(capturedReports).toHaveLength(1);
      expect(capturedReports[0].job_id).toBe(201);
      expect(capturedReports[0].status).toBe('failed');
      expect(capturedReports[0].error).toMatch(/Twitter rate limit/);
    });

    test('refuses to publish AI copy generation error placeholder and reports failed', async () => {
      const capturedReports: any[] = [];

      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string, options: any) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                {
                  id: 202,
                  platform: 'twitter',
                  post_copy: '[AI Copy Generation Failed: Invalid response from Gemini.]'
                }
              ]
            })
          } as any;
        }

        if (url.endsWith('/worker/complete')) {
          capturedReports.push(JSON.parse(options.body));
          return { ok: true, json: async () => ({ success: true }) } as any;
        }

        return { ok: false, status: 404 } as any;
      });

      const mockPoster = jest.fn();

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        fetchFn: mockFetch,
        posterHandler: mockPoster
      });

      const stats = await poller.pollOnce();
      expect(stats.claimed).toBe(1);
      expect(stats.succeeded).toBe(0);
      expect(stats.failed).toBe(1);
      expect(mockPoster).not.toHaveBeenCalled();

      expect(capturedReports).toHaveLength(1);
      expect(capturedReports[0].job_id).toBe(202);
      expect(capturedReports[0].status).toBe('failed');
      expect(capturedReports[0].error).toMatch(/AI copy generation error placeholder/);
    });

    test('catches unhandled exceptions during job execution and reports failed', async () => {
      const capturedReports: any[] = [];

      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string, options: any) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                {
                  id: 301,
                  platform: 'tiktok',
                  post_copy: 'Will explode'
                }
              ]
            })
          } as any;
        }

        if (url.endsWith('/worker/complete')) {
          capturedReports.push(JSON.parse(options.body));
          return { ok: true, json: async () => ({ success: true }) } as any;
        }

        return { ok: false, status: 404 } as any;
      });

      const mockExplodingVideo = jest.fn().mockRejectedValue(new Error('FFmpeg binary missing'));

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        fetchFn: mockFetch,
        generateVideoFn: mockExplodingVideo
      });

      const stats = await poller.pollOnce();
      expect(stats.claimed).toBe(1);
      expect(stats.succeeded).toBe(0);
      expect(stats.failed).toBe(1);

      expect(capturedReports).toHaveLength(1);
      expect(capturedReports[0].job_id).toBe(301);
      expect(capturedReports[0].status).toBe('failed');
      expect(capturedReports[0].error).toMatch(/FFmpeg binary missing/);
    });

    test('renders a TikTok short with its hook, badge, story images and caption timings', async () => {
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                {
                  id: 401,
                  platform: 'tiktok',
                  post_id: 77,
                  post_title: 'Πρωινό Podcast Ενημέρωσης - 12/11/2026',
                  post_copy: 'Λεζάντα του short #κύπρος',
                  audio_url: 'https://presshub.cy/wp-content/uploads/tiktok-short-post-77-2-abcd1234.wav',
                  video_title: 'Νέος μισθός από τον Ιανουάριο',
                  media_url: 'https://presshub.cy/wp-content/uploads/podcast-featured.jpg',
                  tiktok_short: {
                    index: 1,
                    count: 3,
                    topic: 'Κατώτατος μισθός',
                    hook: 'Νέος μισθός από τον Ιανουάριο',
                    images: ['https://presshub.cy/wp-content/uploads/short-1.jpg', '', 'https://presshub.cy/wp-content/uploads/short-2.jpg'],
                    segments: [{ speaker: 1, text: 'Χίλια ευρώ.', start: 0, end: 1.2 }],
                    music_url: 'https://presshub.cy/wp-content/uploads/presshub-music-serious-1.mp3',
                    music_volume: 0.12,
                    mood: 'serious'
                  }
                }
              ]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        return { ok: false, status: 404 } as any;
      });

      const mockGenerateVideo = jest.fn();
      const mockGenerateShort = jest.fn().mockResolvedValue({ filePath: '/tmp/short.mp4', width: 1080, height: 1920, duration: 48, captions: 20, images: 2, music: true });
      const mockPoster = jest.fn().mockResolvedValue({ success: true, platform: 'tiktok', externalPostUrl: 'https://www.tiktok.com/@presshub/video/1' });

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        fetchFn: mockFetch,
        posterHandler: mockPoster,
        generateVideoFn: mockGenerateVideo,
        generateShortFn: mockGenerateShort
      });

      const stats = await poller.pollOnce();
      expect(stats.succeeded).toBe(1);
      expect(mockGenerateVideo).not.toHaveBeenCalled();
      expect(mockGenerateShort).toHaveBeenCalledWith(
        expect.objectContaining({
          hook: 'Νέος μισθός από τον Ιανουάριο',
          topic: 'Κατώτατος μισθός',
          badge: 'ΕΙΔΗΣΗ 2/3',
          audioUrl: 'https://presshub.cy/wp-content/uploads/tiktok-short-post-77-2-abcd1234.wav',
          imageUrls: ['https://presshub.cy/wp-content/uploads/short-1.jpg', 'https://presshub.cy/wp-content/uploads/short-2.jpg'],
          segments: [{ speaker: 1, text: 'Χίλια ευρώ.', start: 0, end: 1.2 }],
          musicUrl: 'https://presshub.cy/wp-content/uploads/presshub-music-serious-1.mp3',
          musicVolume: 0.12
        })
      );
      // The podcast's featured image is never used for a short.
      expect(JSON.stringify(mockGenerateShort.mock.calls[0][0])).not.toContain('podcast-featured.jpg');
      expect(mockPoster).toHaveBeenCalledWith(expect.objectContaining({ mediaPath: '/tmp/short.mp4' }));
      expect(mockPoster).toHaveBeenCalledWith(expect.objectContaining({ copy: 'Λεζάντα του short #κύπρος' }));
      // Shorts carry an AI voice and AI images, so they are posted with TikTok's AI label.
      expect(mockPoster).toHaveBeenCalledWith(expect.objectContaining({ aiGenerated: true }));
    });

    test('renders an Instagram Reel short with generateShortFn instead of square card', async () => {
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                {
                  id: 405,
                  platform: 'instagram',
                  post_id: 77,
                  post_title: 'Πρωινό Podcast Ενημέρωσης - 12/11/2026',
                  post_copy: 'Instagram Reel caption #κύπρος',
                  audio_url: 'https://presshub.cy/wp-content/uploads/tiktok-short-post-77-1-abcd1234.wav',
                  video_title: 'Είδηση ημέρας',
                  tiktok_short: {
                    index: 0,
                    count: 3,
                    topic: 'Οικονομία',
                    hook: 'Είδηση ημέρας',
                    images: ['https://presshub.cy/wp-content/uploads/short-1.jpg'],
                    segments: [{ speaker: 1, text: 'Καλημέρα.', start: 0, end: 1.0 }]
                  }
                }
              ]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        return { ok: false, status: 404 } as any;
      });

      const mockGenerateCard = jest.fn();
      const mockGenerateShort = jest.fn().mockResolvedValue({ filePath: '/tmp/ig-reel.mp4', width: 1080, height: 1920, duration: 35, captions: 10, images: 1, music: false });
      const mockPoster = jest.fn().mockResolvedValue({ success: true, platform: 'instagram', externalPostUrl: 'https://instagram.com/p/ig-405' });

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        fetchFn: mockFetch,
        posterHandler: mockPoster,
        generateCardFn: mockGenerateCard,
        generateShortFn: mockGenerateShort
      });

      const stats = await poller.pollOnce();
      expect(stats.succeeded).toBe(1);
      expect(mockGenerateCard).not.toHaveBeenCalled();
      expect(mockGenerateShort).toHaveBeenCalledWith(expect.objectContaining({ hook: 'Είδηση ημέρας', badge: 'ΕΙΔΗΣΗ 1/3' }));
      expect(mockPoster).toHaveBeenCalledWith(expect.objectContaining({ platform: 'instagram', mediaPath: '/tmp/ig-reel.mp4', copy: 'Instagram Reel caption #κύπρος' }));
      expect(mockPoster.mock.calls[0][0].aiGenerated).toBeUndefined();
    });

    const xShortFetch = (maxSeconds?: number): { fetch: typeof fetch; completes: any[] } => {
      const completes: any[] = [];
      const fetchFn: typeof fetch = jest.fn().mockImplementation(async (url: string, init?: any) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                {
                  id: 410,
                  platform: 'twitter',
                  post_id: 80,
                  post_title: 'Ενημέρωση',
                  post_copy: 'Today in Cyprus https://presshub.cy/?p=80',
                  audio_url: 'https://presshub.cy/wp-content/uploads/brief-80.wav',
                  video_title: 'Η ενημέρωση',
                  media_urls: ['https://presshub.cy/wp-content/uploads/ai-1.jpg'],
                  tiktok_short: {
                    index: 0,
                    count: 1,
                    hook: 'Η ενημέρωση',
                    badge: 'ΕΝΗΜΕΡΩΣΗ',
                    images: ['https://presshub.cy/wp-content/uploads/short-1.jpg'],
                    segments: [{ speaker: 1, text: 'Καλημέρα.', start: 0, end: 1.0 }],
                    ...(maxSeconds !== undefined ? { max_seconds: maxSeconds } : {})
                  }
                }
              ]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          completes.push(JSON.parse(init?.body || '{}'));
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        return { ok: false, status: 404 } as any;
      });
      return { fetch: fetchFn, completes };
    };

    test('renders an X short and posts the video, not the AI images', async () => {
      const { fetch: mockFetch } = xShortFetch(140);
      const mockGenerateShort = jest.fn().mockResolvedValue({ filePath: '/tmp/x-short.mp4', width: 1080, height: 1920, duration: 118, captions: 30, images: 1, music: true });
      const mockPoster = jest.fn().mockResolvedValue({ success: true, platform: 'twitter', externalPostUrl: 'https://x.com/presshubcy/status/1' });
      const poller = new PressHubPoller({ wpUrl: 'https://presshub.cy', workerSecret: 's', fetchFn: mockFetch, posterHandler: mockPoster, generateShortFn: mockGenerateShort });

      const stats = await poller.pollOnce();
      expect(stats.succeeded).toBe(1);
      expect(mockGenerateShort).toHaveBeenCalledWith(expect.objectContaining({ badge: 'ΕΝΗΜΕΡΩΣΗ' }));
      expect(mockPoster).toHaveBeenCalledWith(expect.objectContaining({ platform: 'twitter', mediaPath: '/tmp/x-short.mp4', copy: 'Today in Cyprus https://presshub.cy/?p=80' }));
      expect(mockPoster.mock.calls[0][0].mediaPaths).toBeUndefined();
    });

    test('does not post an X video longer than X takes', async () => {
      const { fetch: mockFetch, completes } = xShortFetch(140);
      const mockGenerateShort = jest.fn().mockResolvedValue({ filePath: '/tmp/x-long.mp4', width: 1080, height: 1920, duration: 151, captions: 30, images: 1, music: false });
      const mockPoster = jest.fn();
      const poller = new PressHubPoller({ wpUrl: 'https://presshub.cy', workerSecret: 's', fetchFn: mockFetch, posterHandler: mockPoster, generateShortFn: mockGenerateShort });

      const stats = await poller.pollOnce();
      expect(stats.failed).toBe(1);
      expect(mockPoster).not.toHaveBeenCalled();
      expect(completes[0]).toEqual(expect.objectContaining({ job_id: 410, status: 'failed' }));
      expect(String(completes[0].error)).toContain("X's 140s limit");
      expect(completes[0].metadata?.short_render_failed).toBeUndefined();
    });

    test('renders a Facebook Reel short and posts the video, not the AI images', async () => {
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                {
                  id: 406,
                  platform: 'facebook',
                  post_id: 78,
                  post_title: 'Άρθρο',
                  post_copy: 'Facebook Reel caption #κύπρος',
                  audio_url: 'https://presshub.cy/wp-content/uploads/tiktok-short-post-78-1-abcd1234.wav',
                  video_title: 'Hook',
                  tiktok_short: { index: 0, count: 1, hook: 'Hook', source: 'article', badge: 'ΑΠΟΨΗ', images: [], segments: [] }
                }
              ]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        return { ok: false, status: 404 } as any;
      });
      const mockGenerateShort = jest.fn().mockResolvedValue({ filePath: '/tmp/fb-reel.mp4', width: 1080, height: 1920, duration: 35, captions: 10, images: 0, music: false });
      const mockPoster = jest.fn().mockResolvedValue({ success: true, platform: 'facebook', externalPostUrl: 'https://www.facebook.com/reel/1234567890' });
      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        fetchFn: mockFetch,
        posterHandler: mockPoster,
        generateShortFn: mockGenerateShort
      });

      const stats = await poller.pollOnce();
      expect(stats.succeeded).toBe(1);
      expect(mockGenerateShort).toHaveBeenCalledWith(expect.objectContaining({ hook: 'Hook', badge: 'ΑΠΟΨΗ' }));
      expect(mockGenerateShort.mock.calls[0][0].endCardLine).toBe('Ολόκληρη η ενημέρωση στο presshub.cy');
      expect(mockPoster).toHaveBeenCalledWith(expect.objectContaining({ platform: 'facebook', mediaPath: '/tmp/fb-reel.mp4', copy: 'Facebook Reel caption #κύπρος' }));
      expect(mockPoster.mock.calls[0][0].mediaPaths).toBeUndefined();
    });

    test('a short in another language gets its end card lines from the claim', async () => {
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                {
                  id: 407,
                  platform: 'facebook',
                  post_id: 78,
                  post_title: 'Άρθρο',
                  post_copy: 'Facebook Reel caption #κύπρος',
                  audio_url: 'https://presshub.cy/wp-content/uploads/tiktok-short-post-78-1-abcd1234.wav',
                  video_title: 'Hook',
                  tiktok_short: { index: 0, count: 1, hook: 'Hook', source: 'article', badge: 'OPINION', lang: 'en', end_card_line: 'Full stories and sources at presshub.cy', end_card_follow: 'Follow for the next update', images: [], segments: [] }
                }
              ]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        return { ok: false, status: 404 } as any;
      });
      const mockGenerateShort = jest.fn().mockResolvedValue({ filePath: '/tmp/fb-reel.mp4', width: 1080, height: 1920, duration: 35, captions: 10, images: 0, music: false });
      const mockPoster = jest.fn().mockResolvedValue({ success: true, platform: 'facebook', externalPostUrl: 'https://www.facebook.com/reel/1234567890' });
      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        fetchFn: mockFetch,
        posterHandler: mockPoster,
        generateShortFn: mockGenerateShort
      });

      const stats = await poller.pollOnce();
      expect(stats.succeeded).toBe(1);
      expect(mockGenerateShort).toHaveBeenCalledWith(expect.objectContaining({ hook: 'Hook', badge: 'OPINION', endCardFollow: 'Follow for the next update' }));
      expect(mockGenerateShort.mock.calls[0][0].endCardLine).toBe('Full stories and sources at presshub.cy');
      expect(mockPoster).toHaveBeenCalledWith(expect.objectContaining({ platform: 'facebook', mediaPath: '/tmp/fb-reel.mp4', copy: 'Facebook Reel caption #κύπρος' }));
      expect(mockPoster.mock.calls[0][0].mediaPaths).toBeUndefined();
    });

    test('saves a TikTok short test render and never posts it', async () => {
      const fs = require('fs');
      const os = require('os');
      const pathMod = require('path');
      const outDir = fs.mkdtempSync(pathMod.join(os.tmpdir(), 'ph-test-render-'));
      const rendered = pathMod.join(outDir, 'short-render.mp4');
      fs.writeFileSync(rendered, 'video');
      const reports: any[] = [];
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string, init?: any) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [{
                id: 403, platform: 'tiktok', post_id: 637, post_copy: 'Λεζάντα', video_title: 'Hook', test_render: true,
                audio_url: 'https://presshub.cy/wp-content/uploads/short.wav',
                tiktok_short: { index: 1, count: 3, hook: 'Hook', images: [], segments: [] }
              }]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          reports.push(JSON.parse(init.body));
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        return { ok: false, status: 404 } as any;
      });
      const mockGenerateShort = jest.fn().mockResolvedValue({ filePath: rendered, width: 1080, height: 1920, duration: 30, captions: 10, images: 0, music: false });
      const mockPoster = jest.fn();
      const poller = new PressHubPoller({ wpUrl: 'https://presshub.cy', workerSecret: 's', fetchFn: mockFetch, posterHandler: mockPoster, generateShortFn: mockGenerateShort, outputDir: outDir });

      const stats = await poller.pollOnce();
      expect(stats.succeeded).toBe(1);
      expect(mockPoster).not.toHaveBeenCalled();
      expect(reports[0]).toEqual(expect.objectContaining({ job_id: 403, status: 'test_rendered' }));
      const saved = reports[0].metadata.test_render_file;
      expect(saved).toContain(pathMod.join('tiktok-short-tests', 'post-637-short-2-'));
      expect(fs.existsSync(saved)).toBe(true);
      fs.rmSync(outDir, { recursive: true, force: true });
    });

    test('uploads every AI post image to X and removes the downloads afterwards', async () => {
      const os = require('os');
      const pathMod = require('path');
      const outDir = fs.mkdtempSync(pathMod.join(os.tmpdir(), 'ph-test-post-images-'));
      const reports: any[] = [];
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string, init?: any) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [{
                id: 510, platform: 'twitter', post_id: 760, post_copy: 'Κείμενο https://presshub.cy/x',
                media_url: 'https://presshub.cy/wp-content/uploads/a.png',
                media_urls: ['https://presshub.cy/wp-content/uploads/a.png', 'https://presshub.cy/wp-content/uploads/b.png', 'https://presshub.cy/wp-content/uploads/missing.png']
              }]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          reports.push(JSON.parse(init.body));
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        if (url.endsWith('/a.png') || url.endsWith('/b.png')) {
          return { ok: true, status: 200, headers: { get: () => 'image/png' }, arrayBuffer: async () => new TextEncoder().encode('png-bytes').buffer } as any;
        }
        return { ok: false, status: 404 } as any;
      });
      let seen: PostOptions | undefined;
      let existedDuringPost = false;
      const mockPoster = jest.fn().mockImplementation(async (options: PostOptions) => {
        seen = options;
        existedDuringPost = (options.mediaPaths || []).every((f) => fs.existsSync(f));
        return { success: true, platform: options.platform, external_url: 'https://x.com/i/status/1', external_id: '1' };
      });
      const poller = new PressHubPoller({ wpUrl: 'https://presshub.cy', workerSecret: 's', fetchFn: mockFetch, posterHandler: mockPoster, outputDir: outDir });

      const stats = await poller.pollOnce();
      expect(stats.succeeded).toBe(1);
      expect(seen?.mediaPaths).toHaveLength(2);
      expect(seen?.mediaPath).toBe(seen?.mediaPaths?.[0]);
      expect(seen?.mediaPaths?.[0]).toMatch(/job-510-1\.png$/);
      expect(existedDuringPost).toBe(true);
      expect((seen?.mediaPaths || []).some((f) => fs.existsSync(f))).toBe(false);
      expect(reports[0]).toEqual(expect.objectContaining({ job_id: 510, status: 'published' }));
      fs.rmSync(outDir, { recursive: true, force: true });
    });

    test('posts an X job without AI images as before (no media)', async () => {
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string) => {
        if (url.endsWith('/worker/claim')) {
          return { ok: true, json: async () => ({ jobs: [{ id: 511, platform: 'twitter', post_copy: 'Κείμενο', media_url: 'https://presshub.cy/featured.jpg' }] }) } as any;
        }
        return { ok: true, json: async () => ({ success: true }) } as any;
      });
      const mockPoster = jest.fn().mockResolvedValue({ success: true, platform: 'twitter', external_id: '2' });
      const poller = new PressHubPoller({ wpUrl: 'https://presshub.cy', workerSecret: 's', fetchFn: mockFetch, posterHandler: mockPoster });
      await poller.pollOnce();
      expect(mockPoster).toHaveBeenCalledWith(expect.objectContaining({ platform: 'twitter', mediaPath: undefined }));
      expect(mockPoster.mock.calls[0][0].mediaPaths).toBeUndefined();
    });

    test('fails a TikTok short that has no audio instead of posting it silent', async () => {
      const reports: any[] = [];
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string, init?: any) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [{ id: 402, platform: 'tiktok', post_copy: 'Λεζάντα', video_title: 'Hook', tiktok_short: { index: 0, count: 1, hook: 'Hook' } }]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          reports.push(JSON.parse(init.body));
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        return { ok: false, status: 404 } as any;
      });
      const mockGenerateShort = jest.fn();
      const mockPoster = jest.fn();
      const poller = new PressHubPoller({ wpUrl: 'https://presshub.cy', workerSecret: 's', fetchFn: mockFetch, posterHandler: mockPoster, generateShortFn: mockGenerateShort });

      const stats = await poller.pollOnce();
      expect(stats.failed).toBe(1);
      expect(mockGenerateShort).not.toHaveBeenCalled();
      expect(mockPoster).not.toHaveBeenCalled();
      expect(reports[0]).toEqual(expect.objectContaining({ job_id: 402, status: 'failed' }));
      expect(reports[0].error).toMatch(/no audio_url/);
      expect(reports[0].metadata).toEqual({ short_render_failed: true });
    });

    test('flags a short that failed to render, but not one that failed to post', async () => {
      const reports: any[] = [];
      const mockFetch: typeof fetch = jest.fn().mockImplementation(async (url: string, init?: any) => {
        if (url.endsWith('/worker/claim')) {
          return {
            ok: true,
            json: async () => ({
              jobs: [
                { id: 410, platform: 'tiktok', post_copy: 'Λεζάντα', video_title: 'Hook', audio_url: 'https://presshub.cy/a.wav', tiktok_short: { index: 0, count: 1, hook: 'Hook', source: 'article', badge: 'ΑΠΟΨΗ' } },
                { id: 411, platform: 'instagram', post_copy: 'Λεζάντα', video_title: 'Hook', audio_url: 'https://presshub.cy/a.wav', tiktok_short: { index: 0, count: 1, hook: 'Hook', source: 'article', badge: 'ΑΠΟΨΗ' } }
              ]
            })
          } as any;
        }
        if (url.endsWith('/worker/complete')) {
          reports.push(JSON.parse(init.body));
          return { ok: true, json: async () => ({ success: true }) } as any;
        }
        return { ok: false, status: 404 } as any;
      });
      const mockGenerateShort = jest.fn()
        .mockRejectedValueOnce(new Error('FFmpeg exited with code 1'))
        .mockResolvedValueOnce({ filePath: '/tmp/ig-reel.mp4', width: 1080, height: 1920, duration: 35, captions: 10, images: 0, music: false });
      const mockPoster = jest.fn().mockRejectedValue(new Error('Instagram upload timed out'));
      const poller = new PressHubPoller({ wpUrl: 'https://presshub.cy', workerSecret: 's', fetchFn: mockFetch, posterHandler: mockPoster, generateShortFn: mockGenerateShort });

      const stats = await poller.pollOnce();
      expect(stats.failed).toBe(2);
      const renderFail = reports.find((r) => r.job_id === 410);
      const postFail = reports.find((r) => r.job_id === 411);
      expect(renderFail).toEqual(expect.objectContaining({ status: 'failed', metadata: { short_render_failed: true } }));
      expect(postFail).toEqual(expect.objectContaining({ status: 'failed' }));
      expect(postFail.metadata).toBeUndefined();
    });
  });

  describe('5. Poller Lifecycle (start & stop)', () => {
    test('start() sets running state and stop() clears timer', () => {
      const mockFetch: typeof fetch = jest.fn().mockResolvedValue({
        ok: true,
        json: async () => ({ jobs: [] })
      } as any);

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        pollIntervalMs: 50000,
        fetchFn: mockFetch
      });

      expect(poller.getRunningStatus()).toBe(false);
      poller.start();
      expect(poller.getRunningStatus()).toBe(true);

      poller.stop();
      expect(poller.getRunningStatus()).toBe(false);
    });
  });

  describe('6. Rich Debugging & Screenshot Capture', () => {
    test('pollOnce logs session status and empty queue status', async () => {
      const logs: string[] = [];
      const spyLog = jest.spyOn(console, 'log').mockImplementation((...args) => {
        logs.push(args.join(' '));
      });

      const mockFetch: typeof fetch = jest.fn().mockResolvedValue({
        ok: true,
        json: async () => ({ ok: true, jobs: [] })
      } as any);

      const poller = new PressHubPoller({
        wpUrl: 'https://presshub.cy',
        workerSecret: 'test-secret',
        fetchFn: mockFetch,
        sessionsDir: TEST_SESSIONS_DIR
      });

      const stats = await poller.pollOnce();
      expect(stats.claimed).toBe(0);

      spyLog.mockRestore();

      expect(logs.some((l) => l.includes('[PressHub Poller] Active sessions reported:'))).toBe(true);
      expect(logs.some((l) => l.includes('Polled WordPress -> claimed 0 jobs'))).toBe(true);
    });

    test('captureErrorScreenshot saves screenshot file to output directory', async () => {
      const { captureErrorScreenshot } = require('../src/automation/posters');
      const mockPage = {
        screenshot: jest.fn().mockImplementation(async ({ path: p }: { path: string }) => {
          fs.writeFileSync(p, 'fake-screenshot-data');
        })
      };

      const outDir = path.join(TEST_DIR, 'debug-screens');
      const savedPath = await captureErrorScreenshot(mockPage, 'twitter', outDir);

      expect(savedPath).toBeDefined();
      expect(fs.existsSync(savedPath!)).toBe(true);
      expect(savedPath!).toContain('debug-error-twitter-');
      expect(mockPage.screenshot).toHaveBeenCalledTimes(1);
    });
  });
});

describe('shortBadge', () => {
  // eslint-disable-next-line @typescript-eslint/no-var-requires
  const { shortBadge } = require('../src/poller');
  test('uses the badge the site sent for an article short', () => {
    expect(shortBadge({ index: 0, count: 1, badge: ' ΑΠΟΨΗ ' })).toBe('ΑΠΟΨΗ');
  });
  test('falls back to the story number of a podcast short', () => {
    expect(shortBadge({ index: 1, count: 3 })).toBe('ΕΙΔΗΣΗ 2/3');
    expect(shortBadge({ index: 0, count: 0, badge: '' })).toBe('ΕΙΔΗΣΗ 1');
  });
});

describe('PressHubPoller job timeout', () => {
  test('times out a hung posterHandler, reports failed, and unlocks subsequent polls', async () => {
    const { PressHubPoller } = require('../src/poller');
    const reported: any[] = [];
    let claimCount = 0;
    const fetchMock = jest.fn(async (url: string, init: any = {}) => {
      if (url.includes('/worker/claim')) {
        claimCount++;
        return {
          ok: true,
          status: 200,
          json: async () => ({
            jobs: claimCount === 1
              ? [{ id: 999, platform: 'twitter', post_id: 1, post_copy: 'Hello' }]
              : []
          })
        } as any;
      }
      if (url.includes('/worker/complete')) {
        reported.push(JSON.parse(init.body));
        return { ok: true, status: 200, json: async () => ({ ok: true }) } as any;
      }
      return { ok: true, status: 200, json: async () => ({}) } as any;
    });

    const poller = new PressHubPoller({
      wpUrl: 'https://presshub.test',
      workerSecret: 'secret123',
      fetchFn: fetchMock as unknown as typeof fetch,
      posterHandler: jest.fn(() => new Promise(() => {})),
      jobTimeoutMs: 50,
      reportRetryDelayMs: 0
    });

    const stats1 = await poller.pollOnce();
    expect(stats1).toEqual({ claimed: 1, succeeded: 0, failed: 1 });
    expect(reported[0]).toMatchObject({
      job_id: 999,
      status: 'failed',
      error: expect.stringContaining('timed out')
    });

    // Subsequent poll is not stuck behind isPolling.
    const stats2 = await poller.pollOnce();
    expect(stats2).toEqual({ claimed: 0, succeeded: 0, failed: 0 });
    expect(claimCount).toBe(2);
  });
});
