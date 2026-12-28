import { PressHubPoller } from '../src/poller';
import { SocialSearchClient, SOCIAL_SEARCH_CAPABILITY } from '../src/research/social-search-client';

const WP = 'https://presshub.test';

function json(body: any, status = 200): any {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (typeof body === 'string' ? body : JSON.stringify(body))
  };
}

function fakeFetch(routes: Record<string, (init: any, url: string) => any>) {
  const calls: { url: string; init: any }[] = [];
  const fetchFn: any = async (url: string, init: any = {}) => {
    calls.push({ url, init });
    for (const [key, handler] of Object.entries(routes)) {
      if (url.includes(key)) return handler(init, url);
    }
    return json({}, 404);
  };
  return { calls, fetchFn };
}

const job = {
  id: 'social:2026-12-20:roads',
  kind: 'topic_social_search',
  attempt: 1,
  date: '2026-12-20',
  slug: 'roads',
  language: 'en',
  locale: 'en-GB',
  queries: [{ query: 'Nicosia road works', language: 'en', locale: 'en-GB' }],
  targets: [
    { platform: 'x', url: 'https://x.com/search?q=Nicosia%20road%20works%20lang%3Aen', label: 'X: Nicosia road works', language: 'en', locale: 'en-GB' },
    { platform: 'tiktok', url: 'https://www.tiktok.com/search/video?q=Nicosia%20road%20works&lang=en', label: 'TikTok: Nicosia road works', language: 'en', locale: 'en-GB' }
  ],
  max_age_hours: 24,
  max_results: 6
};

describe('Topic social search worker job', () => {
  test('poller claims post jobs and announces the topic_social_search capability', async () => {
    expect(SOCIAL_SEARCH_CAPABILITY).toBe('topic_social_search');
    const claims: any[] = [];
    const fetchFn: any = async (url: string, init: any = {}) => {
      if (url.endsWith('/worker/claim')) {
        claims.push(JSON.parse(init.body));
        return json({ ok: true, jobs: [] });
      }
      return json({}, 404);
    };
    const poller = new PressHubPoller({ wpUrl: WP, workerSecret: 's', fetchFn, posterHandler: async () => ({ success: true, platform: 'x' } as any) });
    await poller.pollOnce();
    expect(claims[0].capabilities).toContain('topic_social_search');
  });

  test('claim sends the new capability, scans with the supplied targets and completes with posts', async () => {
    const fx = fakeFetch({
      '/worker/social-search/claim': () => json({ job }),
      '/worker/social-search/complete': () => json({ ok: true })
    });
    const scans: any[] = [];
    const client = new SocialSearchClient({
      wpUrl: WP,
      workerSecret: 's',
      fetchFn: fx.fetchFn,
      scanFn: async (plan) => {
        scans.push(plan);
        return {
          posts: [{ platform: 'x', id: '555', handle: 'official', author_name: 'Official', url: 'https://x.com/official/status/555', text: 'Nicosia road works update.', created_at: '2026-12-20T09:00:00Z', media: { type: 'none', duration_sec: 0 }, metrics: { likes: 1, comments: 0, shares: 0, views: 2 } }],
          errors: []
        };
      }
    });
    const result = await client.runOnce();
    expect(result.ran).toBe(true);
    expect(result.sent).toBe(1);
    expect(result.failed).toBe(0);
    const claimCall = fx.calls.find((c) => c.url.endsWith('/worker/social-search/claim'))!;
    expect(claimCall.url).toBe(`${WP}/wp-json/presshub-social/v1/worker/social-search/claim`);
    expect(claimCall.init.headers['X-PressHub-Secret']).toBe('s');
    expect(JSON.parse(claimCall.init.body)).toEqual({ capabilities: ['topic_social_search'] });
    expect(scans).toHaveLength(1);
    expect(scans[0].targets).toEqual(job.targets);
    expect(scans[0].max_age_hours).toBe(24);
    expect(scans[0].max_per_platform).toBe(6);
    const completeCall = fx.calls.find((c) => c.url.endsWith('/worker/social-search/complete'))!;
    const completeBody = JSON.parse(completeCall.init.body);
    expect(completeBody.id).toBe(job.id);
    expect(completeBody.attempt).toBe(1);
    expect(completeBody.posts).toHaveLength(1);
    expect(completeBody.posts[0].url).toBe('https://x.com/official/status/555');
  });

  test('a scan failure is reported to the fail endpoint with the job id and attempt', async () => {
    const fx = fakeFetch({
      '/worker/social-search/claim': () => json({ job }),
      '/worker/social-search/fail': () => json({ ok: true })
    });
    const client = new SocialSearchClient({
      wpUrl: WP,
      workerSecret: 's',
      fetchFn: fx.fetchFn,
      scanFn: async () => { throw new Error('chrome session missing'); }
    });
    const result = await client.runOnce();
    expect(result.ran).toBe(true);
    expect(result.failed).toBe(1);
    const failCall = fx.calls.find((c) => c.url.endsWith('/worker/social-search/fail'))!;
    expect(JSON.parse(failCall.init.body)).toMatchObject({ id: job.id, attempt: 1, error: expect.stringContaining('chrome session missing') });
  });

  test('an older plugin (404) or empty job stays idle with no scan', async () => {
    const older = fakeFetch({});
    const c1 = new SocialSearchClient({ wpUrl: WP, workerSecret: 's', fetchFn: older.fetchFn, scanFn: async () => ({ posts: [], errors: [] }) });
    expect(await c1.runOnce()).toEqual({ ran: false, sent: 0, accepted: 0, failed: 0 });
    expect(older.calls).toHaveLength(1);
    expect(older.calls[0].url).toBe(`${WP}/wp-json/presshub-social/v1/worker/social-search/claim`);
    const empty = fakeFetch({ '/worker/social-search/claim': () => json({ job: null }) });
    const c2 = new SocialSearchClient({ wpUrl: WP, workerSecret: 's', fetchFn: empty.fetchFn, scanFn: async () => ({ posts: [], errors: [] }) });
    expect(await c2.runOnce()).toEqual({ ran: false, sent: 0, accepted: 0, failed: 0 });
  });
});
