import fs from 'fs';
import os from 'os';
import path from 'path';
import crypto from 'crypto';

const TOKEN = 'ph_exp_abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';
const WP_URL = 'https://presshub.cy';
const EXPORT_ID = 'exp-20261222-190000-abcdef0123';
const NOW = new Date('2026-12-22T19:00:00.000Z');
const FIXED_TTL_HOURS = 24;

type AnyModule = Record<string, any>;
const moduleCache = new Map<string, AnyModule | null>();

function loadModule(relPath: string): AnyModule | null {
  if (moduleCache.has(relPath)) {
    return moduleCache.get(relPath) ?? null;
  }
  let loaded: AnyModule | null = null;
  try {
    const fullPath = path.resolve(__dirname, relPath);
    // eslint-disable-next-line @typescript-eslint/no-var-requires
    loaded = require(fullPath) as AnyModule;
  } catch {
    loaded = null;
  }
  moduleCache.set(relPath, loaded);
  return loaded;
}

function headerValue(headers: any, name: string): string | undefined {
  if (!headers) {
    return undefined;
  }
  const wanted = name.toLowerCase();
  if (typeof headers.get === 'function') {
    const value = headers.get(name);
    return value === null ? undefined : String(value);
  }
  for (const key of Object.keys(headers)) {
    if (key.toLowerCase() === wanted) {
      return String(headers[key]);
    }
  }
  return undefined;
}

function hasHeader(headers: any, name: string): boolean {
  return headerValue(headers, name) !== undefined;
}

function exportJson(overrides: Record<string, any> = {}): string {
  const status = overrides.status ?? 'complete';
  const cuts = overrides.cuts ?? [];
  const problems = overrides.problems ?? [];
  const counts = overrides.counts ?? { app_log: 2, token_log: 1 };
  return JSON.stringify({
    format: 'presshub-export',
    format_version: 1,
    parts: {
      app_log: { status: 'ok', count: counts.app_log ?? 0, entries: [{ line: 'hello' }] },
      token_log: { status: 'ok', count: counts.token_log ?? 0, rows: [] }
    },
    status,
    cuts,
    problems,
    manifest: {
      format: 'presshub-export',
      format_version: 1,
      export_id: EXPORT_ID,
      via: 'export_pull',
      preset: 'minimal',
      include_content: false,
      counts,
      cuts_count: Array.isArray(cuts) ? cuts.length : 0,
      problems_count: Array.isArray(problems) ? problems.length : 0
    }
  });
}

function preflightJson(overrides: Record<string, any> = {}): string {
  return JSON.stringify({
    export_id: EXPORT_ID,
    via: 'export_pull',
    preset: 'minimal',
    include_content: false,
    from_utc: '2026-12-21 19:00:00',
    to_utc: '2026-12-22 19:00:00',
    parts: ['app_log', 'token_log', 'audit_log', 'journalist_questions', 'research_costs'],
    counts: { app_log: 2 },
    part_status: { app_log: 'ok' },
    availability: { app_log: { oldest: '2026-12-20 00:00:00', newest: '2026-12-22 18:00:00' } },
    problems: [],
    warnings: [],
    estimated_cuts: [],
    downloadable_parts: ['app_log'],
    needs_confirmation: false,
    limits: { max_span_days: 31, max_size_mb: 25, max_bytes: 26214400, rate_limit_per_hour: 20 },
    ...overrides
  });
}

function response(opts: {
  status?: number;
  headers?: Record<string, string>;
  body?: string | Uint8Array | ReadableStream<Uint8Array>;
}): Response {
  const status = opts.status ?? 200;
  const headers = new Headers(opts.headers ?? {});
  const body = opts.body === undefined ? null : (opts.body as any);
  return new Response(body, { status, headers });
}

function streamingBody(text: string, splitAt: number): ReadableStream<Uint8Array> {
  const bytes = new TextEncoder().encode(text);
  const first = bytes.slice(0, splitAt);
  const second = bytes.slice(splitAt);
  return new ReadableStream<Uint8Array>({
    start(controller) {
      controller.enqueue(first);
      controller.enqueue(second);
      controller.close();
    }
  });
}

interface FetchCall {
  url: string;
  init: any;
}

function captureFetch(handler: (call: FetchCall, index: number) => Response | Promise<Response>) {
  const calls: FetchCall[] = [];
  const fn = jest.fn(async (url: any, init: any) => {
    const call = { url: String(url), init: init || {} };
    calls.push(call);
    return handler(call, calls.length - 1);
  });
  return { fn: fn as unknown as typeof fetch, calls, mock: fn };
}

function baseEnv(extra: Record<string, string | undefined> = {}): Record<string, string | undefined> {
  return {
    PRESSHUB_WP_URL: WP_URL,
    PRESSHUB_EXPORT_PULL_TOKEN: TOKEN,
    ...extra
  };
}

async function runCli(
  args: string[],
  opts: {
    env?: Record<string, string | undefined>;
    fetchFn?: typeof fetch;
    now?: Date;
  } = {}
): Promise<{ code: number; out: string; err: string }> {
  const cli = loadModule('../src/cli/export');
  expect(cli && typeof cli.runExportCli).toBe('function');
  if (!cli || typeof cli.runExportCli !== 'function') {
    return { code: 99, out: '', err: '' };
  }
  let out = '';
  let err = '';
  const code = await cli.runExportCli(args, {
    env: opts.env ?? baseEnv(),
    fetchFn: opts.fetchFn ?? (() => {
      throw new Error('unexpected fetch call');
    }),
    now: () => opts.now ?? NOW,
    stdout: (text: string) => {
      out += text;
    },
    stderr: (text: string) => {
      err += text;
    }
  });
  return { code: Number(code), out, err };
}

function makeTempRoot(): string {
  return fs.mkdtempSync(path.join(os.tmpdir(), 'presshub-export-cli-test-'));
}

function listDirs(root: string): string[] {
  if (!fs.existsSync(root)) {
    return [];
  }
  return fs.readdirSync(root).filter((name) => {
    try {
      return fs.lstatSync(path.join(root, name)).isDirectory() && !fs.lstatSync(path.join(root, name)).isSymbolicLink();
    } catch {
      return false;
    }
  }).sort();
}

const tempDirs: string[] = [];
afterEach(() => {
  while (tempDirs.length) {
    const dir = tempDirs.pop()!;
    try {
      fs.rmSync(dir, { recursive: true, force: true });
    } catch {
      // ignore cleanup errors in tests
    }
  }
});

describe('Export pull CLI (#513)', () => {
  test('CLI and export modules exist', () => {
    expect(fs.existsSync(path.resolve(__dirname, '../src/cli/export.ts'))).toBe(true);
    expect(fs.existsSync(path.resolve(__dirname, '../src/export/client.ts'))).toBe(true);
    expect(fs.existsSync(path.resolve(__dirname, '../src/export/storage.ts'))).toBe(true);
  });

  test('rejects --token and never prints a token passed on the command line', async () => {
    const fetchFn = captureFetch(() => response({ body: exportJson() }));
    const res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--token', TOKEN], {
      fetchFn: fetchFn.fn
    });
    expect(res.code).not.toBe(0);
    expect(res.err).toContain('--token');
    expect(res.err).not.toContain(TOKEN);
    expect(res.out).not.toContain(TOKEN);
    expect(fetchFn.calls.length).toBe(0);
  });

  test('pull builds the request, streams to disk, writes 0700/0600 files and pull.json without the token', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const payload = exportJson();
    const stream = streamingBody(payload, Math.floor(payload.length / 2));
    const fetchFn = captureFetch(() => response({
      status: 200,
      headers: { 'X-PressHub-Export-Id': EXPORT_ID, 'Content-Type': 'application/json' },
      body: stream
    }));

    const res = await runCli([
      'pull',
      '--preset', 'custom',
      '--parts', 'app_log,research_tool_results',
      '--from', '2026-12-22T16:00:00Z',
      '--to', '2026-12-22T17:00:00Z',
      '--post', '3303,3400',
      '--post', '3500',
      '--include-content',
      '--max-mb', '10',
      '--out-dir', outDir,
      '--json'
    ], { env: baseEnv({ PRESSHUB_EXPORT_TTL_HOURS: String(FIXED_TTL_HOURS) }), fetchFn: fetchFn.fn, now: NOW });

    expect(res.code).toBe(0);
    expect(fetchFn.calls.length).toBe(1);
    const call = fetchFn.calls[0];
    expect(call.url).toBe('https://presshub.cy/wp-json/presshub-social/v1/worker/export');
    expect(call.init.method).toBe('POST');
    expect(call.init.redirect).toBe('error');
    expect(headerValue(call.init.headers, 'authorization')).toBe(`Bearer ${TOKEN}`);
    expect(headerValue(call.init.headers, 'accept')).toBe('application/json');
    expect(headerValue(call.init.headers, 'content-type')).toBe('application/json');
    expect(hasHeader(call.init.headers, 'x-presshub-secret')).toBe(false);
    expect(String(call.init.body)).not.toContain(TOKEN);
    expect(JSON.parse(String(call.init.body))).toEqual({
      preset: 'custom',
      parts: ['app_log', 'research_tool_results'],
      from: '2026-12-22T16:00:00Z',
      to: '2026-12-22T17:00:00Z',
      include_content: true,
      post_ids: [3303, 3400, 3500],
      max_mb: 10
    });

    const dir = path.join(outDir, EXPORT_ID);
    const exportFile = path.join(dir, 'export.json');
    const pullFile = path.join(dir, 'pull.json');
    expect(fs.existsSync(exportFile)).toBe(true);
    expect(fs.readFileSync(exportFile, 'utf8')).toBe(payload);
    expect(fs.existsSync(pullFile)).toBe(true);

    const outJson = JSON.parse(res.out);
    expect(outJson).toEqual({
      export_id: EXPORT_ID,
      dir,
      file: exportFile,
      status: 'complete',
      bytes: Buffer.byteLength(payload),
      sha256: crypto.createHash('sha256').update(payload).digest('hex'),
      counts: { app_log: 2, token_log: 1 },
      cuts: [],
      problems: [],
      expires_at: new Date(NOW.getTime() + FIXED_TTL_HOURS * 3600 * 1000).toISOString()
    });

    const pullMeta = JSON.parse(fs.readFileSync(pullFile, 'utf8'));
    expect(pullMeta.request).toEqual(JSON.parse(String(call.init.body)));
    expect(pullMeta.http_status).toBe(200);
    expect(pullMeta.bytes).toBe(Buffer.byteLength(payload));
    expect(pullMeta.sha256).toBe(crypto.createHash('sha256').update(payload).digest('hex'));
    expect(pullMeta.status).toBe('complete');
    expect(pullMeta.expires_at).toBe(outJson.expires_at);
    expect(pullMeta.export_id).toBe(EXPORT_ID);
    expect(JSON.stringify(pullMeta)).not.toContain(TOKEN);
    expect(pullMeta.request).not.toHaveProperty('token');
    expect(res.out).not.toContain(TOKEN);
    expect(res.err).not.toContain(TOKEN);

    if (process.platform !== 'win32') {
      expect(fs.statSync(dir).mode & 0o777).toBe(0o700);
      expect(fs.statSync(exportFile).mode & 0o777).toBe(0o600);
      expect(fs.statSync(pullFile).mode & 0o777).toBe(0o600);
    }
  });

  test('pull --preflight calls preflight first, then saves preflight.json (0600) alongside export.json', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const preflightSummary = JSON.parse(preflightJson());
    const fetchFn = captureFetch((call, index) => {
      if (index === 0) {
        return response({ status: 200, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(preflightSummary) });
      }
      return response({
        status: 200,
        headers: { 'X-PressHub-Export-Id': EXPORT_ID, 'Content-Type': 'application/json' },
        body: exportJson()
      });
    });

    const res = await runCli([
      'pull', '--preset', 'minimal', '--since', '24h', '--preflight', '--out-dir', outDir, '--json'
    ], { env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }), fetchFn: fetchFn.fn, now: NOW });

    expect(res.code).toBe(0);
    expect(fetchFn.calls.length).toBe(2);
    expect(fetchFn.calls[0].url).toBe('https://presshub.cy/wp-json/presshub-social/v1/worker/export/preflight');
    expect(fetchFn.calls[1].url).toBe('https://presshub.cy/wp-json/presshub-social/v1/worker/export');
    expect(JSON.parse(String(fetchFn.calls[0].init.body))).toEqual(JSON.parse(String(fetchFn.calls[1].init.body)));
    const preflightFile = path.join(outDir, EXPORT_ID, 'preflight.json');
    expect(fs.existsSync(preflightFile)).toBe(true);
    expect(JSON.parse(fs.readFileSync(preflightFile, 'utf8'))).toEqual(preflightSummary);
    if (process.platform !== 'win32') {
      expect(fs.statSync(preflightFile).mode & 0o777).toBe(0o600);
    }
  });

  test('request building maps --since, presets, research parts and optional filters', async () => {
    const cases: Array<{ args: string[]; expected: Record<string, any> }> = [
      {
        args: ['--preset', 'minimal', '--since', '24h'],
        expected: { preset: 'minimal', from: '2026-12-21T19:00:00Z', to: '2026-12-22T19:00:00Z' }
      },
      {
        args: ['--preset', 'standard', '--since', '24h'],
        expected: { preset: 'standard', from: '2026-12-21T19:00:00Z', to: '2026-12-22T19:00:00Z' }
      },
      {
        args: ['--preset', 'full', '--research-date', '2026-12-22', '--include-content', '--max-mb', '40'],
        expected: { preset: 'full', research_date: '2026-12-22', include_content: true, max_mb: 40 }
      },
      {
        args: [
          '--preset', 'custom',
          '--parts', 'research_tool_results,research_approval_rounds,research_comment_reports,journalist_history,journalist_questions,research_costs',
          '--from', '2026-12-22T00:00:00Z',
          '--to', '2026-12-22T23:59:59Z'
        ],
        expected: {
          preset: 'custom',
          parts: [
            'research_tool_results', 'research_approval_rounds', 'research_comment_reports',
            'journalist_history', 'journalist_questions', 'research_costs'
          ],
          from: '2026-12-22T00:00:00Z',
          to: '2026-12-22T23:59:59Z'
        }
      },
      {
        args: [
          '--preset', 'standard',
          '--since', '7d',
          '--posts-in-range',
          '--post-type', 'post,page',
          '--meta-key', '_ep_extra',
          '--meta-key', '_ep_other'
        ],
        expected: {
          preset: 'standard',
          from: '2026-12-15T19:00:00Z',
          to: '2026-12-22T19:00:00Z',
          include_posts_in_range: true,
          post_types: ['post', 'page'],
          meta_keys: ['_ep_extra', '_ep_other']
        }
      }
    ];

    for (const testCase of cases) {
      const fetchFn = captureFetch(() => response({ status: 200, headers: { 'Content-Type': 'application/json' }, body: preflightJson() }));
      const res = await runCli(['preflight', ...testCase.args, '--json'], { env: baseEnv(), fetchFn: fetchFn.fn, now: NOW });
      expect(res.code).toBe(0);
      expect(fetchFn.calls.length).toBe(1);
      expect(JSON.parse(String(fetchFn.calls[0].init.body))).toEqual(testCase.expected);
    }
  });

  test('preflight command prints the summary and creates no export folder or file', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const summary = JSON.parse(preflightJson());
    const fetchFn = captureFetch(() => response({ status: 200, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(summary) }));

    const res = await runCli(['preflight', '--preset', 'standard', '--since', '24h', '--out-dir', outDir, '--json'], {
      env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
      fetchFn: fetchFn.fn,
      now: NOW
    });
    expect(res.code).toBe(0);
    expect(JSON.parse(res.out)).toEqual(summary);
    expect(fs.existsSync(outDir)).toBe(false);
    expect(res.out).not.toContain(TOKEN);
    expect(res.err).not.toContain(TOKEN);

    const human = await runCli(['preflight', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], {
      env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
      fetchFn: fetchFn.fn,
      now: NOW
    });
    expect(human.code).toBe(0);
    expect(human.out).toContain('minimal');
    expect(human.out).toContain('app_log');
    expect(human.out).not.toContain(TOKEN);
    expect(fs.existsSync(outDir)).toBe(false);
  });

  test('missing token, missing WP URL, bad arguments and bad TTL fail without network or token leaks', async () => {
    const fetchFn = captureFetch(() => response({ body: exportJson() }));
    const noToken = await runCli(['pull', '--preset', 'minimal', '--since', '24h'], {
      env: { PRESSHUB_WP_URL: WP_URL },
      fetchFn: fetchFn.fn
    });
    expect(noToken.code).not.toBe(0);
    expect(noToken.err).toContain('PRESSHUB_EXPORT_PULL_TOKEN');

    const noUrl = await runCli(['preflight', '--preset', 'minimal', '--since', '24h'], {
      env: { PRESSHUB_EXPORT_PULL_TOKEN: TOKEN },
      fetchFn: fetchFn.fn
    });
    expect(noUrl.code).not.toBe(0);
    expect(noUrl.err).toContain('PRESSHUB_WP_URL');

    const badCases: string[][] = [
      ['pull', '--preset', 'minimal'],
      ['pull', '--preset', 'minimal', '--from', '2026-12-22T16:00:00Z'],
      ['pull', '--preset', 'minimal', '--since', '24h', '--research-date', '2026-12-22'],
      ['pull', '--preset', 'minimal', '--since', '24x'],
      ['pull', '--preset', 'bogus', '--since', '24h'],
      ['pull', '--preset', 'minimal', '--since', '24h', '--post', 'abc'],
      ['pull', '--preset', 'minimal', '--since', '24h', '--ttl-hours', '0'],
      ['pull', '--preset', 'minimal', '--since', '24h', '--ttl-hours', '169'],
      ['pull', '--preset', 'minimal', '--since', '24h', '--max-mb', '0'],
      ['pull', '--preset', 'minimal', '--since', '24h', '--unknown-flag'],
      ['delete', '../outside'],
      ['cleanup', '--local', '--json']
    ];
    for (const args of badCases) {
      const res = await runCli(args, { env: baseEnv(), fetchFn: fetchFn.fn });
      expect(res.code).not.toBe(0);
      expect(res.err).not.toContain(TOKEN);
      expect(res.out).not.toContain(TOKEN);
    }
    expect(fetchFn.calls.length).toBe(0);
  });

  test('non-200 responses fail, leave no partial folder, include Retry-After and redact echoed tokens', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const fetchFn = captureFetch(() => response({
      status: 429,
      headers: { 'Retry-After': '120', 'Content-Type': 'application/json' },
      body: JSON.stringify({ code: 'export_rate_limited', message: `Too many requests; token ${TOKEN} is rate limited` })
    }));
    const res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir, '--json'], {
      env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
      fetchFn: fetchFn.fn,
      now: NOW
    });
    expect(res.code).not.toBe(0);
    expect(res.err).toContain('429');
    expect(res.err).toContain('Too many requests');
    expect(res.err).not.toContain(TOKEN);
    expect(res.out).not.toContain(TOKEN);
    expect(listDirs(outDir)).toEqual([]);
  });

  test('invalid JSON, missing or unsafe export ID and stream failure leave no partial files', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');

    const invalidJson = captureFetch(() => response({
      status: 200,
      headers: { 'X-PressHub-Export-Id': EXPORT_ID },
      body: '{not valid json'
    }));
    const r1 = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir, '--json'], {
      env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
      fetchFn: invalidJson.fn,
      now: NOW
    });
    expect(r1.code).not.toBe(0);
    expect(listDirs(outDir)).toEqual([]);

    for (const badId of ['', '../escape', 'exp/../../escape', 'EXP-UPPER', 'exp_under']) {
      const bad = captureFetch(() => response({
        status: 200,
        headers: badId === '' ? {} : { 'X-PressHub-Export-Id': badId },
        body: exportJson()
      }));
      const res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir, '--json'], {
        env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
        fetchFn: bad.fn,
        now: NOW
      });
      expect(res.code).not.toBe(0);
      expect(listDirs(outDir)).toEqual([]);
      expect(fs.existsSync(path.join(root, 'escape'))).toBe(false);
    }

    const failingBody = new ReadableStream<Uint8Array>({
      start(controller) {
        controller.enqueue(new TextEncoder().encode('{"format":"presshub-export"'));
        controller.error(new Error('connection dropped'));
      }
    });
    const streamFail = captureFetch(() => response({
      status: 200,
      headers: { 'X-PressHub-Export-Id': EXPORT_ID },
      body: failingBody
    }));
    const r3 = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir, '--json'], {
      env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
      fetchFn: streamFail.fn,
      now: NOW
    });
    expect(r3.code).not.toBe(0);
    expect(listDirs(outDir)).toEqual([]);
    expect(fs.existsSync(path.join(outDir, EXPORT_ID))).toBe(false);
  });

  test('--fail-on-partial makes a partial export exit non-zero while still writing the files', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const partialPayload = exportJson({
      status: 'partial',
      cuts: [{ part: 'app_log', reason: 'max_size', limit_bytes: 10, exported_count: 1, total_count: 5 }],
      problems: [{ part: 'qa_reviews', code: 'table_missing', message: 'missing' }]
    });
    const strictId = 'exp-20261222-190001-abcdef0124';
    const fetchFn = captureFetch((_call, index) => response({
      status: 200,
      headers: { 'X-PressHub-Export-Id': index === 0 ? EXPORT_ID : strictId },
      body: partialPayload
    }));
    const ok = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir, '--json'], {
      env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
      fetchFn: fetchFn.fn,
      now: NOW
    });
    expect(ok.code).toBe(0);
    expect(JSON.parse(ok.out).status).toBe('partial');
    expect(JSON.parse(ok.out).cuts).toHaveLength(1);
    expect(JSON.parse(ok.out).problems).toHaveLength(1);
    expect(fs.existsSync(path.join(outDir, EXPORT_ID, 'export.json'))).toBe(true);

    const strict = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir, '--fail-on-partial', '--json'], {
      env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
      fetchFn: fetchFn.fn,
      now: NOW
    });
    expect(strict.code).not.toBe(0);
    expect(JSON.parse(strict.out).status).toBe('partial');
    expect(fs.existsSync(path.join(outDir, strictId, 'export.json'))).toBe(true);
  });

  test('delete removes one export without needing a token or WP URL and refuses traversal/symlinks', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const exportDir = path.join(outDir, EXPORT_ID);
    fs.mkdirSync(exportDir, { recursive: true });
    fs.writeFileSync(path.join(exportDir, 'export.json'), '{}');
    const outside = path.join(root, 'outside');
    fs.mkdirSync(outside, { recursive: true });
    fs.writeFileSync(path.join(outside, 'keep.txt'), 'keep');

    const res = await runCli(['delete', EXPORT_ID, '--out-dir', outDir, '--json'], { env: {} });
    expect(res.code).toBe(0);
    expect(fs.existsSync(exportDir)).toBe(false);
    expect(JSON.parse(res.out)).toEqual({ export_id: EXPORT_ID, dir: exportDir, deleted: true });
    expect(res.out).not.toContain(TOKEN);

    expect((await runCli(['delete', '../outside', '--out-dir', outDir], { env: {} })).code).not.toBe(0);
    expect((await runCli(['delete', 'exp-ok/../../outside', '--out-dir', outDir], { env: {} })).code).not.toBe(0);
    expect((await runCli(['delete', 'EXP-UPPER', '--out-dir', outDir], { env: {} })).code).not.toBe(0);
    expect(fs.existsSync(path.join(outside, 'keep.txt'))).toBe(true);

    const linkPath = path.join(outDir, 'exp-symlink');
    fs.symlinkSync(outside, linkPath);
    const linkDelete = await runCli(['delete', 'exp-symlink', '--out-dir', outDir], { env: {} });
    expect(linkDelete.code).not.toBe(0);
    expect(fs.readFileSync(path.join(outside, 'keep.txt'), 'utf8')).toBe('keep');
  });

  test('cleanup removes only expired export directories and --local works without a token or WP URL', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const mkdir = (name: string, pullMeta?: Record<string, any>, mtime?: Date) => {
      const dir = path.join(outDir, name);
      fs.mkdirSync(dir, { recursive: true });
      if (pullMeta) {
        fs.writeFileSync(path.join(dir, 'pull.json'), JSON.stringify(pullMeta));
      }
      if (mtime) {
        fs.utimesSync(dir, mtime, mtime);
      }
      return dir;
    };
    const oldMtime = new Date(NOW.getTime() - 48 * 3600 * 1000);
    mkdir('exp-old', { export_id: 'exp-old', expires_at: '2026-12-22T18:00:00.000Z' }, oldMtime);
    mkdir('exp-future', { export_id: 'exp-future', expires_at: '2026-12-23T19:00:00.000Z' }, oldMtime);
    mkdir('exp-nopull', undefined, oldMtime);
    mkdir('exp-recent', undefined, new Date(NOW.getTime() - 60 * 1000));
    fs.writeFileSync(path.join(outDir, 'notes.txt'), 'old file');
    fs.utimesSync(path.join(outDir, 'notes.txt'), oldMtime, oldMtime);
    const outside = path.join(root, 'outside');
    fs.mkdirSync(outside, { recursive: true });
    fs.writeFileSync(path.join(outside, 'keep.txt'), 'keep');
    fs.symlinkSync(outside, path.join(outDir, 'exp-symlink'));

    const res = await runCli(['cleanup', '--out-dir', outDir, '--json'], { env: {}, now: NOW });
    expect(res.code).toBe(0);
    const summary = JSON.parse(res.out);
    expect(summary.dir).toBe(outDir);
    expect(summary.removed.sort()).toEqual(['exp-nopull', 'exp-old']);
    expect(summary.kept.sort()).toEqual(['exp-future', 'exp-recent']);
    expect(fs.existsSync(path.join(outDir, 'exp-old'))).toBe(false);
    expect(fs.existsSync(path.join(outDir, 'exp-nopull'))).toBe(false);
    expect(fs.existsSync(path.join(outDir, 'exp-future'))).toBe(true);
    expect(fs.existsSync(path.join(outDir, 'exp-recent'))).toBe(true);
    expect(fs.existsSync(path.join(outDir, 'notes.txt'))).toBe(true);
    expect(fs.lstatSync(path.join(outDir, 'exp-symlink')).isSymbolicLink()).toBe(true);
    expect(fs.readFileSync(path.join(outside, 'keep.txt'), 'utf8')).toBe('keep');

    const localDir = path.join(root, 'local');
    const mkLocal = (name: string, expiresAt?: string, mtime?: Date) => {
      const dir = path.join(localDir, name);
      fs.mkdirSync(dir, { recursive: true });
      if (expiresAt) {
        fs.writeFileSync(path.join(dir, 'pull.json'), JSON.stringify({ export_id: name, expires_at: expiresAt }));
      }
      if (mtime) {
        fs.utimesSync(dir, mtime, mtime);
      }
    };
    mkLocal('exp-local-old', '2026-12-22T18:00:00.000Z', oldMtime);
    mkLocal('exp-local-future', '2026-12-23T19:00:00.000Z', oldMtime);
    mkLocal('exp-local-mtime', undefined, new Date(NOW.getTime() - 2 * 3600 * 1000));
    const localRes = await runCli(['cleanup', '--local', localDir, '--ttl-hours', '1', '--json'], { env: {}, now: NOW });
    expect(localRes.code).toBe(0);
    const localSummary = JSON.parse(localRes.out);
    expect(localSummary.removed.sort()).toEqual(['exp-local-mtime', 'exp-local-old']);
    expect(localSummary.kept).toEqual(['exp-local-future']);
    expect(fs.existsSync(path.join(localDir, 'exp-local-old'))).toBe(false);
    expect(fs.existsSync(path.join(localDir, 'exp-local-future'))).toBe(true);
    expect(localRes.out).not.toContain(TOKEN);

    const missing = await runCli(['cleanup', '--local', path.join(root, 'does-not-exist'), '--json'], { env: {}, now: NOW });
    expect(missing.code).toBe(0);
    expect(JSON.parse(missing.out).removed).toEqual([]);
  });

  test('pull and preflight sweep expired exports before making the request', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const expired = path.join(outDir, 'exp-stale');
    fs.mkdirSync(expired, { recursive: true });
    fs.writeFileSync(path.join(expired, 'pull.json'), JSON.stringify({
      export_id: 'exp-stale',
      expires_at: '2026-12-22T18:00:00.000Z'
    }));

    let existedDuringFetch = true;
    const fetchFn = captureFetch(() => {
      existedDuringFetch = fs.existsSync(expired);
      return response({ status: 200, headers: { 'Content-Type': 'application/json' }, body: preflightJson() });
    });
    const res = await runCli(['preflight', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir, '--json'], {
      env: baseEnv({ PRESSHUB_EXPORT_DIR: outDir }),
      fetchFn: fetchFn.fn,
      now: NOW
    });
    expect(res.code).toBe(0);
    expect(existedDuringFetch).toBe(false);
    expect(fs.existsSync(expired)).toBe(false);
  });
  test('slice 3 extras: --parts auto-custom, --since s/m/h/d and final token scrub of stdout/pull.json', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const leakedToken = TOKEN;
    const secondSecret = 'ph_exp_deadbeef0123456789abcdef0123456789abcdef0123456789abcdef012345';
    const exportBody = exportJson({
      problems: [{ code: 'leaked', message: `export problem leaks ${leakedToken} and ${secondSecret}` }],
      cuts: [{ part: 'app_log', reason: `cut reason ${leakedToken}` }]
    });
    const preflightBody = preflightJson({
      warnings: [`preflight warning leaks ${leakedToken} and ${secondSecret}`],
      problems: [{ code: 'warn', message: `preflight problem ${leakedToken}` }]
    });
    const fetchFn = captureFetch((call) => {
      if (call.url.endsWith('/worker/export/preflight')) {
        return response({ status: 200, headers: { 'Content-Type': 'application/json' }, body: preflightBody });
      }
      return response({
        status: 200,
        headers: { 'X-PressHub-Export-Id': EXPORT_ID, 'Content-Type': 'application/json' },
        body: streamingBody(exportBody, 25)
      });
    });

    const res = await runCli([
      'pull',
      '--parts', 'research_tool_results',
      '--since', '90m',
      '--preflight',
      '--out-dir', outDir,
      '--json'
    ], { env: baseEnv(), fetchFn: fetchFn.fn, now: NOW });

    expect(res.code).toBe(0);
    expect(JSON.parse(String(fetchFn.calls[0].init.body))).toEqual({
      preset: 'custom',
      parts: ['research_tool_results'],
      from: '2026-12-22T17:30:00Z',
      to: '2026-12-22T19:00:00Z'
    });
    expect(String(fetchFn.calls[0].init.body)).not.toContain(TOKEN);

    const dir = path.join(outDir, EXPORT_ID);
    const pullText = fs.readFileSync(path.join(dir, 'pull.json'), 'utf8');
    const preflightText = fs.readFileSync(path.join(dir, 'preflight.json'), 'utf8');
    expect(res.out).not.toContain(TOKEN);
    expect(res.out).not.toContain(secondSecret);
    expect(res.out).not.toContain('ph_exp_');
    expect(pullText).not.toContain(TOKEN);
    expect(pullText).not.toContain(secondSecret);
    expect(pullText).not.toContain('ph_exp_');
    expect(preflightText).not.toContain(TOKEN);
    expect(preflightText).not.toContain(secondSecret);
    expect(preflightText).not.toContain('ph_exp_');
    const outJson = JSON.parse(res.out);
    expect(outJson.problems[0].message).toContain('[redacted]');
    const pullMeta = JSON.parse(pullText);
    expect(pullMeta.problems[0].message).toContain('[redacted]');
    expect(pullMeta.cuts[0].reason).toContain('[redacted]');
    expect(JSON.parse(preflightText).warnings[0]).toContain('[redacted]');
    // export.json remains the exact streamed bytes.
    expect(fs.readFileSync(path.join(dir, 'export.json'), 'utf8')).toBe(exportBody);

    const standalonePreflight = captureFetch(() => response({
      status: 200,
      headers: { 'Content-Type': 'application/json' },
      body: preflightJson({ warnings: [`standalone warning ${TOKEN} ${secondSecret}`] })
    }));
    const preflightRes = await runCli(['preflight', '--preset', 'minimal', '--since', '24h', '--out-dir', path.join(root, 'preflight-sweep'), '--json'], {
      env: baseEnv(),
      fetchFn: standalonePreflight.fn,
      now: NOW
    });
    expect(preflightRes.code).toBe(0);
    expect(preflightRes.out).not.toContain(TOKEN);
    expect(preflightRes.out).not.toContain(secondSecret);
    expect(preflightRes.out).not.toContain('ph_exp_');
    expect(JSON.parse(preflightRes.out).warnings[0]).toContain('[redacted]');

    for (const [since, from] of [
      ['30s', '2026-12-22T18:59:30Z'],
      ['45m', '2026-12-22T18:15:00Z'],
      ['12h', '2026-12-22T07:00:00Z'],
      ['7d', '2026-12-15T19:00:00Z']
    ]) {
      const spanFetch = captureFetch(() => response({ status: 200, headers: { 'Content-Type': 'application/json' }, body: preflightJson() }));
      const spanRes = await runCli(['preflight', '--preset', 'minimal', '--since', since, '--out-dir', path.join(root, `sweep-${since}`), '--json'], {
        env: baseEnv(),
        fetchFn: spanFetch.fn,
        now: NOW
      });
      expect(spanRes.code).toBe(0);
      const body = JSON.parse(String(spanFetch.calls[0].init.body));
      expect(body.from).toBe(from);
      expect(body.to).toBe('2026-12-22T19:00:00Z');
    }
    const badSpan = captureFetch(() => response({ status: 200, body: preflightJson() }));
    const badRes = await runCli(['preflight', '--preset', 'minimal', '--since', '90x'], { env: baseEnv(), fetchFn: badSpan.fn, now: NOW });
    expect(badRes.code).not.toBe(0);
    expect(badSpan.calls.length).toBe(0);
  });

  test('slice 3 extras: cleanup skips and reports badly named folders, files and symlinks', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const outDir = path.join(root, 'exports');
    const oldMtime = new Date(NOW.getTime() - 48 * 3600 * 1000);
    const mk = (name: string, expiresAt: string) => {
      const dir = path.join(outDir, name);
      fs.mkdirSync(dir, { recursive: true });
      fs.writeFileSync(path.join(dir, 'pull.json'), JSON.stringify({ export_id: name, expires_at: expiresAt }));
      fs.utimesSync(dir, oldMtime, oldMtime);
    };
    mk('exp-old', '2026-12-22T18:00:00.000Z');
    mk('Bad_Name', '2026-12-22T18:00:00.000Z');
    mk('bad.name', '2026-12-22T18:00:00.000Z');
    mk('exp-future', '2026-12-23T19:00:00.000Z');
    const notes = path.join(outDir, 'notes.txt');
    fs.writeFileSync(notes, 'old file');
    fs.utimesSync(notes, oldMtime, oldMtime);
    const outside = path.join(root, 'outside');
    fs.mkdirSync(outside, { recursive: true });
    fs.writeFileSync(path.join(outside, 'keep.txt'), 'keep');
    fs.symlinkSync(outside, path.join(outDir, 'exp-symlink'));

    const res = await runCli(['cleanup', '--out-dir', outDir, '--json'], { env: {}, now: NOW });
    expect(res.code).toBe(0);
    const summary = JSON.parse(res.out);
    expect(summary.removed).toEqual(['exp-old']);
    expect(summary.kept).toEqual(['exp-future']);
    expect(summary.skipped.sort()).toEqual(['Bad_Name', 'bad.name', 'exp-symlink', 'notes.txt']);
    expect(fs.existsSync(path.join(outDir, 'exp-old'))).toBe(false);
    expect(fs.existsSync(path.join(outDir, 'Bad_Name'))).toBe(true);
    expect(fs.existsSync(path.join(outDir, 'bad.name'))).toBe(true);
    expect(fs.existsSync(notes)).toBe(true);
    expect(fs.lstatSync(path.join(outDir, 'exp-symlink')).isSymbolicLink()).toBe(true);
    expect(fs.readFileSync(path.join(outside, 'keep.txt'), 'utf8')).toBe('keep');

    const localDir = path.join(root, 'local');
    for (const [name, expires] of [['exp-local-old', '2026-12-22T18:00:00.000Z'], ['Bad_Local', '2026-12-22T18:00:00.000Z']]) {
      const dir = path.join(localDir, name);
      fs.mkdirSync(dir, { recursive: true });
      fs.writeFileSync(path.join(dir, 'pull.json'), JSON.stringify({ export_id: name, expires_at: expires }));
    }
    const localRes = await runCli(['cleanup', '--local', localDir, '--json'], { env: {}, now: NOW });
    expect(localRes.code).toBe(0);
    const localSummary = JSON.parse(localRes.out);
    expect(localSummary.removed).toEqual(['exp-local-old']);
    expect(localSummary.kept).toEqual([]);
    expect(localSummary.skipped).toEqual(['Bad_Local']);
    expect(fs.existsSync(path.join(localDir, 'exp-local-old'))).toBe(false);
    expect(fs.existsSync(path.join(localDir, 'Bad_Local'))).toBe(true);
  });

  test('slice 3 extras: failed pulls remove a newly-created empty base folder but keep a pre-existing one', async () => {
    const root = makeTempRoot();
    tempDirs.push(root);
    const invalidFetch = () => captureFetch(() => response({
      status: 200,
      headers: { 'X-PressHub-Export-Id': EXPORT_ID, 'Content-Type': 'application/json' },
      body: 'not json'
    }));
    const newOutDir = path.join(root, 'new-exports');
    const failNew = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', newOutDir, '--json'], {
      env: baseEnv(),
      fetchFn: invalidFetch().fn,
      now: NOW
    });
    expect(failNew.code).not.toBe(0);
    expect(fs.existsSync(newOutDir)).toBe(false);

    const existingOutDir = path.join(root, 'existing-exports');
    fs.mkdirSync(existingOutDir, { recursive: true });
    const failExisting = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', existingOutDir, '--json'], {
      env: baseEnv(),
      fetchFn: invalidFetch().fn,
      now: NOW
    });
    expect(failExisting.code).not.toBe(0);
    expect(fs.existsSync(existingOutDir)).toBe(true);
    expect(fs.readdirSync(existingOutDir)).toEqual([]);
  });
});
