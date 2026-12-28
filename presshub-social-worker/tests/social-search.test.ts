import {
  buildSocialSearchPlan,
  buildSocialSearchTargets,
  SocialSearchClient,
  SOCIAL_SEARCH_CAPABILITY
} from '../src/research/social-search-client';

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

describe('Research topic social search targets', () => {
  test('uses the topic-chosen language and locale and never hard-codes lang:el or Cyprus', () => {
    const job = {
      id: 'social_search:2026-12-20:roads',
      query: 'Kıbrıs yol çalışması',
      language: 'tr',
      locale: 'tr-TR',
      since: '2026-12-13',
      platforms: ['x', 'tiktok'],
      max_posts: 5
    };
    const targets = buildSocialSearchTargets(job);
    expect(targets).toHaveLength(2);
    const x = targets.find((t) => t.platform === 'x')!;
    const q = new URL(x.url).searchParams.get('q') || '';
    expect(q).toBe('Kıbrıs yol çalışması lang:tr since:2026-12-13 -filter:replies -filter:retweets');
    expect(q).not.toContain('lang:el');
    expect(x.url.toLowerCase()).not.toContain('cyprus');
    expect(x.locale).toBe('tr-TR');
    const tt = targets.find((t) => t.platform === 'tiktok')!;
    expect(new URL(tt.url).searchParams.get('q')).toBe('Kıbrıs yol çalışması');
    expect(tt.locale).toBe('tr-TR');
  });

  test('English/topic locale and empty language behave correctly', () => {
    const en = buildSocialSearchTargets({ id: 1, query: 'road works', language: 'en', locale: 'en-GB', since: '2026-12-18' });
    const xq = new URL(en.find((t) => t.platform === 'x')!.url).searchParams.get('q') || '';
    expect(xq).toContain('lang:en');
    expect(xq).toContain('since:2026-12-18');
    expect(xq).not.toContain('lang:el');

    const noLang = buildSocialSearchTargets({ id: 2, query: 'road works' });
    const nq = new URL(noLang.find((t) => t.platform === 'x')!.url).searchParams.get('q') || '';
    expect(nq).not.toMatch(/lang:/);
    expect(nq).toContain('-filter:replies -filter:retweets');
    expect(noLang.find((t) => t.platform === 'x')!.locale).toBeUndefined();

    expect(buildSocialSearchTargets({ id: 3, query: '   ' })).toEqual([]);
    expect(buildSocialSearchTargets({ id: 4, query: 'x', platforms: ['x'] }).map((t) => t.platform)).toEqual(['x']);
  });

  test('plan carries the job id, post cap, window and targets', () => {
    const now = Date.parse('2026-12-20T12:00:00Z');
    const plan = buildSocialSearchPlan(
      { id: 'job-1', query: 'road works', language: 'en', locale: 'en-GB', since: '2026-12-13', max_posts: 7 },
      now
    );
    expect(plan.enabled).toBe(true);
    expect(plan.due).toBe(true);
    expect(plan.run_id).toBe('job-1');
    expect(plan.max_per_platform).toBe(7);
    expect(plan.max_age_hours).toBeGreaterThanOrEqual(168);
    expect(plan.targets).toHaveLength(2);
  });
});

describe('SocialSearchClient', () => {
  const job = {
    id: 'social_search:2026-12-20:roads',
    kind: 'social_search',
    attempt: 1,
    date: '2026-12-20',
    slug: 'roads',
    query: 'Kıbrıs yol çalışması',
    language: 'tr',
    locale: 'tr-TR',
    since: '2026-12-13',
    until: '2026-12-20',
    platforms: ['x', 'tiktok'],
    max_posts: 12
  };
  const post = {
    platform: 'x' as const,
    id: '123',
    handle: 'official',
    author_name: 'Official',
    url: 'https://x.com/official/status/123',
    text: 'Kıbrıs yol çalışması başladı',
    created_at: '2026-12-20T09:00:00Z',
    media: { type: 'none' as const, duration_sec: 0 },
    metrics: { likes: 1, comments: 0, shares: 0, views: 10 }
  };

  test('claims with the new capability, scans the job language/locale and completes with posts', async () => {
    let claimed = false;
    let completedBody: any = null;
    const fx = fakeFetch({
      '/worker/social-search/claim': (init) => {
        if (!claimed) {
          claimed = true;
          return json({ enabled: true, job });
        }
        return json({ enabled: true, job: null });
      },
      '/worker/social-search/complete': (init) => {
        completedBody = JSON.parse(init.body);
        return json({ ok: true });
      }
    });
    const scanFn = jest.fn(async (plan) => ({ posts: [post], errors: [{ platform: 'tiktok', url: 'u', error: 'challenge' }] }));
    const client = new SocialSearchClient({ wpUrl: WP, workerSecret: 's', fetchFn: fx.fetchFn, scanFn: scanFn as any });
    const out = await client.runOnce();

    expect(out).toEqual({ ran: true, sent: 1, completed: true, errors: 1 });
    const claim = fx.calls.find((c) => c.url.includes('/worker/social-search/claim'))!;
    expect(claim.url).toBe(`${WP}/wp-json/presshub-social/v1/worker/social-search/claim`);
    expect(claim.init.method).toBe('POST');
    expect(claim.init.headers['X-PressHub-Secret']).toBe('s');
    expect(claim.init.headers.Authorization).toBe('Bearer s');
    expect(JSON.parse(claim.init.body)).toEqual({ capabilities: [SOCIAL_SEARCH_CAPABILITY], kinds: ['social_search'] });
    expect(SOCIAL_SEARCH_CAPABILITY).toBe('research_social_search');

    expect(scanFn).toHaveBeenCalledTimes(1);
    const plan: any = scanFn.mock.calls[0][0];
    const xTarget = plan.targets.find((t: any) => t.platform === 'x');
    expect(new URL(xTarget.url).searchParams.get('q')).toContain('lang:tr');
    expect(new URL(xTarget.url).searchParams.get('q')).not.toContain('lang:el');
    expect(xTarget.locale).toBe('tr-TR');

    expect(completedBody).toEqual({ id: job.id, attempt: 1, posts: [post] });
    // No second job: idle.
    expect(await client.runOnce()).toEqual({ ran: false, sent: 0, completed: false, errors: 0 });
  });

  test('older plugin (404) or disabled claim stays idle without scanning', async () => {
    const older = fakeFetch({});
    const scanFn = jest.fn();
    const c1 = new SocialSearchClient({ wpUrl: WP, workerSecret: 's', fetchFn: older.fetchFn, scanFn: scanFn as any });
    expect(await c1.runOnce()).toEqual({ ran: false, sent: 0, completed: false, errors: 0 });
    expect(older.calls).toHaveLength(1);
    expect(scanFn).not.toHaveBeenCalled();

    const disabled = fakeFetch({
      '/worker/social-search/claim': () => json({ enabled: false, job })
    });
    const c2 = new SocialSearchClient({ wpUrl: WP, workerSecret: 's', fetchFn: disabled.fetchFn, scanFn: scanFn as any });
    expect(await c2.runOnce()).toEqual({ ran: false, sent: 0, completed: false, errors: 0 });
    expect(scanFn).not.toHaveBeenCalled();
  });

  test('missing query job is reported failed without scraping', async () => {
    const fx = fakeFetch({
      '/worker/social-search/claim': () => json({ enabled: true, job: { ...job, query: '  ' } }),
      '/worker/social-search/fail': (init) => json({ ok: true })
    });
    const scanFn = jest.fn();
    const c = new SocialSearchClient({ wpUrl: WP, workerSecret: 's', fetchFn: fx.fetchFn, scanFn: scanFn as any });
    expect(await c.runOnce()).toEqual({ ran: true, sent: 0, completed: false, errors: 1 });
    expect(scanFn).not.toHaveBeenCalled();
    const fail = fx.calls.find((x) => x.url.includes('/worker/social-search/fail'))!;
    expect(JSON.parse(fail.init.body)).toEqual({ id: job.id, attempt: 1, error: 'missing query' });
  });

  test('scan failure reports the job failed with its claim attempt', async () => {
    const fx = fakeFetch({
      '/worker/social-search/claim': () => json({ enabled: true, job }),
      '/worker/social-search/fail': () => json({ ok: true })
    });
    const scanFn = jest.fn(async () => {
      throw new Error('browser offline');
    });
    const c = new SocialSearchClient({ wpUrl: WP, workerSecret: 's', fetchFn: fx.fetchFn, scanFn: scanFn as any });
    expect(await c.runOnce()).toEqual({ ran: true, sent: 0, completed: false, errors: 1 });
    const fail = fx.calls.find((x) => x.url.includes('/worker/social-search/fail'))!;
    expect(JSON.parse(fail.init.body)).toEqual({ id: job.id, attempt: 1, error: 'browser offline' });
    expect(fx.calls.some((x) => x.url.includes('/complete'))).toBe(false);
  });

  test('complete ok:false is surfaced as not completed without a fail report', async () => {
    const fx = fakeFetch({
      '/worker/social-search/claim': () => json({ enabled: true, job }),
      '/worker/social-search/complete': () => json({ ok: false })
    });
    const scanFn = jest.fn(async () => ({ posts: [], errors: [] }));
    const c = new SocialSearchClient({ wpUrl: WP, workerSecret: 's', fetchFn: fx.fetchFn, scanFn: scanFn as any });
    expect(await c.runOnce()).toEqual({ ran: true, sent: 0, completed: false, errors: 0 });
    expect(fx.calls.some((x) => x.url.includes('/fail'))).toBe(false);
  });
});
