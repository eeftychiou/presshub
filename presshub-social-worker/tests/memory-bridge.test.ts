import { MemoryBridge, DEFAULT_MEMORY_TIMEOUTS } from '../src/memory/memory-bridge';

test('DEFAULT_MEMORY_TIMEOUTS.recallMs gives 240s headroom for CT 109 reranking while searchMs stays at 120s', () => {
  expect(DEFAULT_MEMORY_TIMEOUTS.recallMs).toBe(240_000);
  expect(DEFAULT_MEMORY_TIMEOUTS.searchMs).toBe(120_000);
});

const WP = 'https://presshub.test';
const HS = 'http://127.0.0.1:9178';

function json(body: any, status = 200): any {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (typeof body === 'string' ? body : JSON.stringify(body))
  };
}

function textResp(body: string, status: number): any {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => {
      throw new Error('not json');
    },
    text: async () => body
  };
}

/** Fake fetch routing both WordPress and Hindsight URLs and recording all calls. */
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

/** A request that never answers, until its abort signal fires. */
const hang = (init: any) =>
  new Promise((_resolve, reject) => {
    init.signal.addEventListener('abort', () => reject(init.signal.reason));
  });

describe('MemoryBridge', () => {
  test('claim 404 (older plugin) and enabled: false stay idle with no Hindsight calls', async () => {
    const older = fakeFetch({});
    const b1 = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: older.fetchFn });
    expect(await b1.runOnce()).toEqual({ ran: false, retained: 0, recalled: 0, failed: 0 });
    expect(older.calls).toHaveLength(1);
    expect(older.calls[0].url).toBe(`${WP}/wp-json/presshub-social/v1/worker/memory/claim`);
    expect(older.calls[0].init.headers['X-PressHub-Secret']).toBe('s');
    expect(older.calls[0].init.headers.Authorization).toBe('Bearer s');

    const disabled = fakeFetch({
      '/worker/memory/claim': () => json({ enabled: false, job: { id: 1, kind: 'retain', bank: 'presshub', documents: [] } })
    });
    const b2 = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: disabled.fetchFn });
    expect(await b2.runOnce()).toEqual({ ran: false, retained: 0, recalled: 0, failed: 0 });
    expect(disabled.calls.some((c) => c.url.startsWith(HS))).toBe(false);
  });

  test('PUTs bank once across multiple runs and retries if bank setup failed', async () => {
    let claimCount = 0;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        claimCount++;
        if (claimCount === 1 || claimCount === 3) {
          return json({
            enabled: true,
            job: {
              id: claimCount,
              kind: 'retain',
              attempt: 1,
              bank: 'presshub',
              documents: [{ document_id: `doc-${claimCount}`, content: 'hello', timestamp: '2026-12-04T10:00:00Z', metadata: {} }]
            }
          });
        }
        return json({ enabled: true, job: null });
      },
      '/v1/default/banks/presshub/memories': () => json({ ok: true }),
      '/v1/default/banks/presshub': () => json({ ok: true }, 200),
      '/worker/memory/complete': () => json({ ok: true })
    });

    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    expect(await bridge.runOnce()).toEqual({ ran: true, retained: 1, recalled: 0, failed: 0 });
    expect(await bridge.runOnce()).toEqual({ ran: true, retained: 1, recalled: 0, failed: 0 });

    const bankPuts = fx.calls.filter((c) => c.url === `${HS}/v1/default/banks/presshub` && c.init.method === 'PUT');
    expect(bankPuts).toHaveLength(1);
    expect(JSON.parse(bankPuts[0].init.body)).toEqual({
      retain_mission: 'PressHub\'s news coverage in Greek, English and Turkish: Cyprus and the Turkish Cypriot community, Greece, Turkey, the EU and Europe, and international news. Who did what, when, and what was claimed.'
    });

    // Failure on first PUT should NOT cache the bank, so next run retries PUT
    let failPut = true;
    let c2 = 0;
    const fxRetry = fakeFetch({
      '/worker/memory/claim': () => {
        c2++;
        if (c2 === 1 || c2 === 2) {
          return json({
            enabled: true,
            job: { id: c2, kind: 'retain', bank: 'presshub', documents: [] }
          });
        }
        return json({ enabled: true, job: null });
      },
      '/v1/default/banks/presshub/memories': () => json({ ok: true }),
      '/v1/default/banks/presshub': () => {
        if (failPut) {
          failPut = false;
          return textResp('bank error', 500);
        }
        return json({}, 409); // 409 is also treated as success
      },
      '/worker/memory/complete': () => json({ ok: true }),
      '/worker/memory/fail': () => json({ ok: true })
    });
    const bridgeRetry = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fxRetry.fetchFn, maxJobsPerRun: 1 });
    expect(await bridgeRetry.runOnce()).toEqual({ ran: true, retained: 0, recalled: 0, failed: 1 });
    expect(await bridgeRetry.runOnce()).toEqual({ ran: true, retained: 1, recalled: 0, failed: 0 });
    const puts2 = fxRetry.calls.filter((c) => c.url === `${HS}/v1/default/banks/presshub` && c.init.method === 'PUT');
    expect(puts2).toHaveLength(2);
  });

  test('retain sends expected body shape (update_mode replace, stringified metadata) and completes', async () => {
    let claimed = false;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        if (claimed) return json({ enabled: true, job: null });
        claimed = true;
        return json({
          enabled: true,
          job: {
            id: 42,
            kind: 'retain',
            attempt: 1,
            bank: 'presshub',
            documents: [
              {
                document_id: 'dossier-2026-12-04-morning',
                content: 'Νέα από την Κύπρο',
                timestamp: '2026-12-04T08:00:00Z',
                metadata: { post_id: 123, edition: 'morning', verified: true, empty: null },
                tags: ['cyprus', 'briefing']
              }
            ]
          }
        });
      },
      '/v1/default/banks/presshub/memories': () => json({ ok: true }),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ ok: true })
    });

    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    const res = await bridge.runOnce();
    expect(res).toEqual({ ran: true, retained: 1, recalled: 0, failed: 0 });

    const retainCall = fx.calls.find((c) => c.url === `${HS}/v1/default/banks/presshub/memories`)!;
    expect(retainCall.init.method).toBe('POST');
    expect(JSON.parse(retainCall.init.body)).toEqual({
      items: [
        {
          content: 'Νέα από την Κύπρο',
          timestamp: '2026-12-04T08:00:00Z',
          document_id: 'dossier-2026-12-04-morning',
          context: 'PressHub daily dossier',
          metadata: { post_id: '123', edition: 'morning', verified: 'true', empty: '' },
          tags: ['cyprus', 'briefing'],
          update_mode: 'replace'
        }
      ],
      async: true
    });

    const completeCall = fx.calls.find((c) => c.url.endsWith('/worker/memory/complete'))!;
    expect(JSON.parse(completeCall.init.body)).toEqual({ id: 42, attempt: 1 });
  });

  test('recall maps occurred_start/mentioned_at, sets query_timestamp, caps at limit*3 and completes', async () => {
    let claimed = false;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        if (claimed) return json({ enabled: true, job: null });
        claimed = true;
        return json({
          enabled: true,
          job: {
            id: 99,
            kind: 'recall',
            attempt: 1,
            bank: 'presshub',
            query: 'ενέργεια Κύπρος',
            limit: 1,
            date: '2026-12-04'
          }
        });
      },
      '/v1/default/banks/presshub/memories/recall': () =>
        json({
          results: [
            { id: 'u1', text: 'm1', occurred_start: '2026-12-01', document_id: 'd1', metadata: { topic: 'energy' } },
            { text: 'm2', mentioned_at: '2026-12-02', document_id: 'd2' },
            { text: 'm3', occurred_start: '2026-12-03', mentioned_at: '2026-11-30' },
            { text: 'm4-over-limit', occurred_start: '2026-12-04', document_id: 'd4' }
          ]
        }),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ ok: true })
    });

    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    const res = await bridge.runOnce();
    expect(res).toEqual({ ran: true, retained: 0, recalled: 1, failed: 0 });

    const recallCall = fx.calls.find((c) => c.url === `${HS}/v1/default/banks/presshub/memories/recall`)!;
    expect(JSON.parse(recallCall.init.body)).toEqual({
      query: 'ενέργεια Κύπρος',
      budget: 'mid',
      max_tokens: 4096,
      query_timestamp: '2026-12-04T23:59:59Z'
    });

    const completeCall = fx.calls.find((c) => c.url.endsWith('/worker/memory/complete'))!;
    expect(JSON.parse(completeCall.init.body)).toEqual({
      id: 99,
      attempt: 1,
      memories: [
        { id: 'u1', text: 'm1', date: '2026-12-01', document_id: 'd1', metadata: { topic: 'energy' } },
        { id: '', text: 'm2', date: '2026-12-02', document_id: 'd2', metadata: {} },
        { id: '', text: 'm3', date: '2026-12-03', document_id: '', metadata: {} }
      ]
    });
  });

  test('Hindsight 500 reports failure with HTTP status and first 200 chars of body', async () => {
    const longBody = 'X'.repeat(250);
    let claimed = false;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        if (claimed) return json({ enabled: true, job: null });
        claimed = true;
        return json({ enabled: true, job: { id: 7, kind: 'retain', bank: 'presshub', documents: [] } });
      },
      '/v1/default/banks/presshub/memories': () => textResp(longBody, 500),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/fail': () => json({ ok: true })
    });

    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    const res = await bridge.runOnce();
    expect(res).toEqual({ ran: true, retained: 0, recalled: 0, failed: 1 });

    const failCall = fx.calls.find((c) => c.url.endsWith('/worker/memory/fail'))!;
    expect(JSON.parse(failCall.init.body)).toEqual({
      id: 7,
      error: `Hindsight retain failed with HTTP 500: ${'X'.repeat(200)}`
    });
    expect(fx.calls.some((c) => c.url.endsWith('/worker/memory/complete'))).toBe(false);
  });

  test('complete 409 is dropped without a fail call', async () => {
    let claimed = false;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        if (claimed) return json({ enabled: true, job: null });
        claimed = true;
        return json({ enabled: true, job: { id: 8, kind: 'retain', bank: 'presshub', documents: [] } });
      },
      '/v1/default/banks/presshub/memories': () => json({ ok: true }),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ code: 'conflict' }, 409),
      '/worker/memory/fail': () => json({ ok: true })
    });

    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    const res = await bridge.runOnce();
    expect(res).toEqual({ ran: true, retained: 0, recalled: 0, failed: 0 });
    expect(fx.calls.some((c) => c.url.endsWith('/worker/memory/fail'))).toBe(false);
  });

  test('complete answering ok: false (claim no longer held) is dropped without a fail call', async () => {
    let claimed = false;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        if (claimed) return json({ enabled: true, job: null });
        claimed = true;
        return json({ enabled: true, job: { id: 'recall:2026-12-04:k', kind: 'recall', bank: 'presshub', query: 'q', limit: 5, date: '2026-12-04' } });
      },
      '/v1/default/banks/presshub/memories/recall': () => json({ results: [] }),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ ok: false }),
      '/worker/memory/fail': () => json({ ok: true })
    });
    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    expect(await bridge.runOnce()).toEqual({ ran: true, retained: 0, recalled: 0, failed: 0 });
    expect(fx.calls.some((c) => c.url.endsWith('/worker/memory/fail'))).toBe(false);
  });

  test('timeout during Hindsight call fails the job and reports failure', async () => {
    let claimed = false;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        if (claimed) return json({ enabled: true, job: null });
        claimed = true;
        return json({ enabled: true, job: { id: 9, kind: 'retain', bank: 'presshub', documents: [] } });
      },
      '/v1/default/banks/presshub/memories': (init) => hang(init),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/fail': () => json({ ok: true })
    });

    const bridge = new MemoryBridge({
      wpUrl: WP,
      workerSecret: 's',
      hindsightUrl: HS,
      fetchFn: fx.fetchFn,
      timeouts: { requestMs: 40 }
    });
    const res = await bridge.runOnce();
    expect(res).toEqual({ ran: true, retained: 0, recalled: 0, failed: 1 });
    const failCall = fx.calls.find((c) => c.url.endsWith('/worker/memory/fail'))!;
    expect(JSON.parse(failCall.init.body)).toEqual({
      id: 9,
      error: 'Hindsight retain timed out after 0 s'
    });
  });

  test('running guard prevents concurrent runOnce cycles', async () => {
    let release: () => void = () => undefined;
    const fx = fakeFetch({
      '/worker/memory/claim': () =>
        new Promise((resolve) => {
          release = () => resolve(json({ enabled: true, job: null }));
        })
    });

    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    const first = bridge.runOnce();
    expect(await bridge.runOnce()).toEqual({ ran: false, retained: 0, recalled: 0, failed: 0 });
    release();
    await first;
    expect(fx.calls).toHaveLength(1);
  });

  test('respects maxJobsPerRun and continues after a failed job', async () => {
    let nextId = 0;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        nextId++;
        return json({
          enabled: true,
          job: {
            id: nextId,
            kind: 'retain',
            bank: 'presshub',
            documents: [{ document_id: `d-${nextId}`, content: 'x', timestamp: '2026-12-04T00:00:00Z', metadata: {} }]
          }
        });
      },
      '/v1/default/banks/presshub/memories': (init) => {
        const body = JSON.parse(init.body);
        if (body.items[0].document_id === 'd-1') return textResp('boom', 500);
        return json({ ok: true });
      },
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ ok: true }),
      '/worker/memory/fail': () => json({ ok: true })
    });

    const bridge = new MemoryBridge({
      wpUrl: WP,
      workerSecret: 's',
      hindsightUrl: HS,
      fetchFn: fx.fetchFn,
      maxJobsPerRun: 3
    });
    const res = await bridge.runOnce();
    expect(res).toEqual({ ran: true, retained: 2, recalled: 0, failed: 1 });
    const claims = fx.calls.filter((c) => c.url.endsWith('/worker/memory/claim'));
    expect(claims).toHaveLength(3);
  });

  describe('async retain operations', () => {
    test('waits on every id in operation_ids', async () => {
      let claimed = false;
      const seen: string[] = [];
      const fx = fakeFetch({
        '/worker/memory/claim': () => {
          if (claimed) return json({ enabled: true, job: null });
          claimed = true;
          return json({ enabled: true, job: { id: 'r', kind: 'retain', bank: 'presshub', documents: [{ document_id: 'd', content: 'x', timestamp: '2026-12-03T12:00:00Z' }] } });
        },
        '/operations/': (_i: any, url: string) => { seen.push(url.split('/').pop()!); return json({ operation_id: 'x', status: 'completed' }); },
        '/v1/default/banks/presshub/memories': () => json({ success: true, bank_id: 'presshub', items_count: 1, async: true, operation_id: 'a', operation_ids: ['a', 'b'] }),
        '/v1/default/banks/presshub': () => json({}, 200),
        '/worker/memory/complete': () => json({ ok: true })
      });
      const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn, sleepFn: async () => undefined });
      expect(await bridge.runOnce()).toEqual({ ran: true, retained: 1, recalled: 0, failed: 0 });
      expect(seen).toEqual(['a', 'b']);
    });

    test('status not_found fails the job', async () => {
      let claimed = false;
      const fx = fakeFetch({
        '/worker/memory/claim': () => {
          if (claimed) return json({ enabled: true, job: null });
          claimed = true;
          return json({ enabled: true, job: { id: 'r', kind: 'retain', bank: 'presshub', documents: [] } });
        },
        '/operations/': () => json({ operation_id: 'a', status: 'not_found' }),
        '/v1/default/banks/presshub/memories': () => json({ success: true, async: true, operation_id: 'a' }),
        '/v1/default/banks/presshub': () => json({}, 200),
        '/worker/memory/fail': () => json({ ok: true })
      });
      const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn, sleepFn: async () => undefined });
      expect(await bridge.runOnce()).toEqual({ ran: true, retained: 0, recalled: 0, failed: 1 });
      const fail = fx.calls.find((c) => c.url.endsWith('/worker/memory/fail'))!;
      expect(JSON.parse(fail.init.body).error).toBe('Hindsight retain operation a is not_found');
    });

    function opFixture(statuses: any[]) {
      let claimed = false;
      let polls = 0;
      const fx = fakeFetch({
        '/worker/memory/claim': () => {
          if (claimed) return json({ enabled: true, job: null });
          claimed = true;
          return json({ enabled: true, job: { id: 'retain:dossier:2026-12-03', kind: 'retain', attempt: 2, bank: 'presshub', documents: [{ document_id: 'dossier:2026-12-03:a', content: 'x', timestamp: '2026-12-03T12:00:00Z' }] } });
        },
        '/v1/default/banks/presshub/operations/op-1': () => {
          const st = statuses[Math.min(polls, statuses.length - 1)];
          polls++;
          return typeof st === 'function' ? st() : json(st);
        },
        '/v1/default/banks/presshub/memories': () => json({ success: true, bank_id: 'presshub', items_count: 1, async: true, operation_id: 'op-1', operation_ids: null }),
        '/v1/default/banks/presshub': () => json({}, 200),
        '/worker/memory/complete': () => json({ ok: true }),
        '/worker/memory/fail': () => json({ ok: true })
      });
      return { fx, polls: () => polls };
    }
    const noSleep = async () => undefined;

    test('polls the operation until it completes, then completes the job with its attempt', async () => {
      const { fx, polls } = opFixture([{ status: 'pending' }, { status: 'processing' }, { status: 'completed' }]);
      const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn, sleepFn: noSleep });
      expect(await bridge.runOnce()).toEqual({ ran: true, retained: 1, recalled: 0, failed: 0 });
      expect(polls()).toBe(3);
      const complete = fx.calls.find((c) => c.url.endsWith('/worker/memory/complete'))!;
      expect(JSON.parse(complete.init.body)).toEqual({ id: 'retain:dossier:2026-12-03', attempt: 2 });
    });

    test('a slow or failing check is retried; a failed operation fails the job', async () => {
      const { fx } = opFixture([() => { throw new Error('socket hang up'); }, { status: 'failed', error_message: 'LLM quota' }]);
      const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn, sleepFn: noSleep });
      expect(await bridge.runOnce()).toEqual({ ran: true, retained: 0, recalled: 0, failed: 1 });
      const fail = fx.calls.find((c) => c.url.endsWith('/worker/memory/fail'))!;
      expect(JSON.parse(fail.init.body).error).toBe('Hindsight retain operation op-1 failed: LLM quota');
    });

    test('an operation that never finishes fails after retainMs', async () => {
      const { fx } = opFixture([{ status: 'processing' }]);
      const bridge = new MemoryBridge({
        wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn,
        sleepFn: () => new Promise((r) => setTimeout(r, 5)),
        timeouts: { retainMs: 30, pollMs: 5 }
      });
      expect(await bridge.runOnce()).toEqual({ ran: true, retained: 0, recalled: 0, failed: 1 });
      const fail = fx.calls.find((c) => c.url.endsWith('/worker/memory/fail'))!;
      expect(JSON.parse(fail.init.body).error).toMatch(/^Hindsight retain timed out after 0 s \(operation op-1\)$/);
    });
  });
});

describe('retain wait', () => {
  test('waits up to 55 minutes, under the plugin\'s 60-minute claim', () => {
    expect(DEFAULT_MEMORY_TIMEOUTS.retainMs).toBe(55 * 60 * 1000);
    expect(DEFAULT_MEMORY_TIMEOUTS.retainMs).toBeLessThan(3600 * 1000);
  });
});

describe('retain mission from PressHub Settings', () => {
  test('sends the plugin\'s mission, again only when it changes', async () => {
    let mission = 'Mission A';
    let n = 0;
    const fx = fakeFetch({
      '/worker/memory/claim': () => {
        n++;
        return n % 2 === 1
          ? json({ enabled: true, mission, job: { id: n, kind: 'retain', attempt: 1, bank: 'presshub', documents: [] } })
          : json({ enabled: true, mission, job: null });
      },
      '/v1/default/banks/presshub/memories': () => json({ ok: true }),
      '/v1/default/banks/presshub': () => json({ ok: true }),
      '/worker/memory/complete': () => json({ ok: true })
    });
    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    await bridge.runOnce();
    await bridge.runOnce();
    mission = 'Mission B';
    await bridge.runOnce();
    const puts = fx.calls
      .filter((c) => c.url === `${HS}/v1/default/banks/presshub` && c.init.method === 'PUT')
      .map((c) => JSON.parse(c.init.body).retain_mission);
    expect(puts).toEqual(['Mission A', 'Mission B']);
  });

  /** One job, then an empty queue. */
  function oneJob(job: any) {
    let claimed = false;
    return () => {
      if (claimed) return json({ enabled: true, job: null });
      claimed = true;
      return json({ enabled: true, job: { attempt: 1, bank: 'presshub', ...job } });
    };
  }

  test('claim names the job kinds this worker runs', async () => {
    const fx = fakeFetch({ '/worker/memory/claim': () => json({ enabled: true, job: null }) });
    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    await bridge.runOnce();
    expect(JSON.parse(fx.calls[0].init.body)).toEqual({ kinds: ['retain', 'recall', 'search', 'invalidate', 'forget'] });
  });

  test('search: recall and list text search per query, merged by id, reported with ids', async () => {
    const fx = fakeFetch({
      '/worker/memory/claim': oneJob({ id: 'search:c1', kind: 'search', queries: ['Ατταλίδου βουλευτής Volt', 'Volt'], limit: 20 }),
      '/memories/recall': () => json({ results: [{ id: 'a', text: 'Η Ατταλίδου είναι βουλευτής του Volt', document_id: 'dossier:2026-11-02:x', occurred_start: '2026-11-02' }] }),
      '/memories/list': () => json({ items: [{ id: 'a', text: 'dup' }, { id: 'b', text: 'Volt MP Attalidou', mentioned_at: '2026-10-01' }] }),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ ok: true })
    });
    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    expect(await bridge.runOnce()).toEqual({ ran: true, retained: 0, recalled: 1, failed: 0 });
    expect(fx.calls.filter((c) => c.url.includes('/memories/recall'))).toHaveLength(2);
    const list = fx.calls.filter((c) => c.url.includes('/memories/list'));
    expect(list).toHaveLength(2);
    expect(list[0].url).toBe(`${HS}/v1/default/banks/presshub/memories/list?q=${encodeURIComponent('Ατταλίδου βουλευτής Volt')}&limit=20`);
    const body = JSON.parse(fx.calls.find((c) => c.url.endsWith('/worker/memory/complete'))!.init.body);
    expect(body.id).toBe('search:c1');
    expect(body.memories.map((m: any) => [m.id, m.text])).toEqual([
      ['a', 'Η Ατταλίδου είναι βουλευτής του Volt'],
      ['b', 'Volt MP Attalidou']
    ]);
  });

  test('search: a Hindsight without list text search falls back to recall alone', async () => {
    const fx = fakeFetch({
      '/worker/memory/claim': oneJob({ id: 'search:c1', kind: 'search', queries: ['q1', 'q2'], limit: 5 }),
      '/memories/recall': () => json([{ id: 'a', text: 'x' }]),
      '/memories/list': () => json({ detail: 'Not Found' }, 404),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ ok: true })
    });
    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    expect((await bridge.runOnce()).recalled).toBe(1);
    expect(fx.calls.filter((c) => c.url.includes('/memories/list'))).toHaveLength(1);
  });

  test('invalidate: PATCH state invalidated per memory, 404 reported as missing', async () => {
    const fx = fakeFetch({
      '/worker/memory/claim': oneJob({ id: 'invalidate:c1:x', kind: 'invalidate', memory_ids: ['a', 'b', 'bad id!'], reason: 'PressHub correction c1' }),
      '/memories/a': () => json({ id: 'a', state: 'invalidated' }),
      '/memories/b': () => json({ detail: 'Memory not found' }, 404),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ ok: true })
    });
    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    expect(await bridge.runOnce()).toEqual({ ran: true, retained: 1, recalled: 0, failed: 0 });
    const patch = fx.calls.find((c) => c.url === `${HS}/v1/default/banks/presshub/memories/a`)!;
    expect(patch.init.method).toBe('PATCH');
    expect(JSON.parse(patch.init.body)).toEqual({ state: 'invalidated', reason: 'PressHub correction c1' });
    expect(fx.calls.some((c) => c.url.includes('bad'))).toBe(false);
    const body = JSON.parse(fx.calls.find((c) => c.url.endsWith('/worker/memory/complete'))!.init.body);
    expect(body).toEqual({ id: 'invalidate:c1:x', attempt: 1, invalidated: ['a'], missing: ['b'] });
  });

  test('invalidate: a Hindsight without PATCH reports a failure that says so', async () => {
    const fx = fakeFetch({
      '/worker/memory/claim': oneJob({ id: 'invalidate:c1:x', kind: 'invalidate', memory_ids: ['a'] }),
      '/memories/a': () => json({ detail: 'Method Not Allowed' }, 405),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/fail': () => json({ ok: true })
    });
    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    expect((await bridge.runOnce()).failed).toBe(1);
    const fail = JSON.parse(fx.calls.find((c) => c.url.endsWith('/worker/memory/fail'))!.init.body);
    expect(fail.error).toContain('cannot invalidate memories');
  });

  test('forget: DELETE each document; one already gone is fine', async () => {
    const fx = fakeFetch({
      '/worker/memory/claim': oneJob({ id: 'forget:x', kind: 'forget', document_ids: ['correction:c1', 'correction:c2'] }),
      '/documents/correction%3Ac1': () => json({ deleted: true }),
      '/documents/correction%3Ac2': () => json({ detail: 'Not Found' }, 404),
      '/v1/default/banks/presshub': () => json({}, 200),
      '/worker/memory/complete': () => json({ ok: true })
    });
    const bridge = new MemoryBridge({ wpUrl: WP, workerSecret: 's', hindsightUrl: HS, fetchFn: fx.fetchFn });
    expect(await bridge.runOnce()).toEqual({ ran: true, retained: 1, recalled: 0, failed: 0 });
    const del = fx.calls.filter((c) => c.url.includes('/documents/'));
    expect(del.map((c) => c.init.method)).toEqual(['DELETE', 'DELETE']);
  });
});
