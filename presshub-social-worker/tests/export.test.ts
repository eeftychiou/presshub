import http from 'http';
import fs from 'fs';
import os from 'os';
import path from 'path';
import crypto from 'crypto';

const load = (p: string): any => {
  try {
    return require(p);
  } catch {
    return null;
  }
};
const clientMod = load('../src/export/client');
const cliMod = load('../src/cli/export');

interface RecordedRequest {
  method: string;
  url: string;
  headers: http.IncomingHttpHeaders;
  body: string;
}

async function startServer(handler: (req: RecordedRequest, res: http.ServerResponse) => void) {
  const requests: RecordedRequest[] = [];
  const server = http.createServer((req, res) => {
    const chunks: Buffer[] = [];
    req.on('data', (chunk) => chunks.push(Buffer.from(chunk)));
    req.on('end', () => {
      const recorded: RecordedRequest = {
        method: req.method || '',
        url: req.url || '',
        headers: req.headers,
        body: Buffer.concat(chunks).toString('utf8')
      };
      requests.push(recorded);
      try {
        handler(recorded, res);
      } catch (err) {
        res.statusCode = 500;
        res.end('handler error');
      }
    });
  });
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', () => resolve()));
  const address = server.address() as any;
  return {
    url: `http://127.0.0.1:${address.port}`,
    requests,
    close: () => new Promise<void>((resolve) => server.close(() => resolve()))
  };
}

function makeExportDoc(exportId: string, overrides: Record<string, any> = {}): Record<string, any> {
  return {
    format: 'presshub-export',
    format_version: 1,
    generated_at: '2026-12-25T12:00:00+00:00',
    status: 'complete',
    cuts: [],
    problems: [],
    parts: { app_log: { status: 'ok', count: 3, notes: [], availability: [] } },
    manifest: {
      format: 'presshub-export',
      format_version: 1,
      generated_at: '2026-12-25T12:00:00+00:00',
      timezone: 'Europe/Nicosia',
      from_local: '2026-12-24 14:00:00',
      to_local: '2026-12-25 14:00:00',
      from_utc: '2026-12-24 12:00:00',
      to_utc: '2026-12-25 12:00:00',
      limits: { max_span_days: 31, max_size_mb: 25 },
      selected: ['app_log'],
      skipped: [],
      parts: { app_log: { status: 'ok', count: 3 } },
      counts: { app_log: 3 },
      cuts_count: 0,
      problems_count: 0,
      export_id: exportId,
      via: 'export_pull',
      preset: 'minimal',
      include_content: false
    },
    ...overrides
  };
}

function writeJsonResponse(res: http.ServerResponse, status: number, payload: any, headers: Record<string, string> = {}) {
  const body = JSON.stringify(payload);
  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Length': String(Buffer.byteLength(body)),
    ...headers
  });
  res.end(body);
}

function writeStreamExport(res: http.ServerResponse, exportId: string, doc: Record<string, any>, chunked = true) {
  const body = JSON.stringify(doc);
  res.writeHead(200, {
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Disposition': `attachment; filename="presshub-export-from-to.json"`,
    'X-PressHub-Export-Id': exportId,
    'X-Content-Type-Options': 'nosniff',
    'Cache-Control': 'no-store, no-cache, must-revalidate'
  });
  if (chunked) {
    const mid = Math.floor(body.length / 2);
    res.write(body.slice(0, mid));
    res.end(body.slice(mid));
  } else {
    res.end(body);
  }
}

async function runCli(
  argv: string[],
  env: Record<string, string | undefined>,
  now = new Date('2026-12-25T12:00:00Z')
): Promise<{ code: number; stdout: string; stderr: string }> {
  const out: string[] = [];
  const err: string[] = [];
  const code = await cliMod.runCli(argv, {
    env,
    now,
    stdout: (text: string) => out.push(String(text)),
    stderr: (text: string) => err.push(String(text))
  });
  return { code, stdout: out.join(''), stderr: err.join('') };
}

function tmpDir(prefix: string): string {
  return fs.mkdtempSync(path.join(os.tmpdir(), prefix));
}

const posix = process.platform !== 'win32';
const modeOf = (p: string): number => fs.statSync(p).mode & 0o777;
const TOKEN = 'ph_exp_' + 'ab'.repeat(32);

describe('Export pull worker CLI', () => {
  const cleanups: Array<() => void | Promise<void>> = [];
  afterEach(async () => {
    while (cleanups.length) {
      const fn = cleanups.pop()!;
      try {
        await fn();
      } catch {}
    }
  });
  const useServer = async (handler: (req: RecordedRequest, res: http.ServerResponse) => void) => {
    const server = await startServer(handler);
    cleanups.push(() => server.close());
    return server;
  };
  const useTmp = (prefix = 'presshub-export-test-') => {
    const dir = tmpDir(prefix);
    cleanups.push(() => fs.rmSync(dir, { recursive: true, force: true }));
    return dir;
  };

  test('export CLI and client modules exist', () => {
    expect(clientMod).toBeTruthy();
    expect(cliMod).toBeTruthy();
    expect(typeof cliMod.runCli).toBe('function');
  });

  test('builds request bodies for all presets, research parts and flags with token only in Authorization header', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const server = await useServer((req, res) => {
      if (req.url.endsWith('/worker/export/preflight')) {
        writeJsonResponse(res, 200, { export_id: 'exp-preflight', parts: ['app_log'], counts: { app_log: 1 } });
      } else {
        writeStreamExport(res, 'exp-pull', makeExportDoc('exp-pull'));
      }
    });
    const outDir = path.join(useTmp(), 'exports');
    const baseEnv = {
      PRESSHUB_WP_URL: server.url,
      PRESSHUB_EXPORT_PULL_TOKEN: TOKEN,
      PRESSHUB_EXPORT_DIR: outDir,
      PRESSHUB_EXPORT_TTL_HOURS: '24'
    };
    const fixedNow = new Date('2026-12-25T12:00:00Z');

    let res = await runCli(['preflight', '--preset', 'minimal', '--since', '24h', '--json'], baseEnv, fixedNow);
    expect(res.code).toBe(0);
    expect(server.requests).toHaveLength(1);
    let req = server.requests[0];
    expect(req.method).toBe('POST');
    expect(req.url).toBe('/wp-json/presshub-social/v1/worker/export/preflight');
    expect(req.headers.authorization).toBe(`Bearer ${TOKEN}`);
    expect(req.headers.accept).toContain('application/json');
    expect(req.headers['x-presshub-secret']).toBeUndefined();
    let body = JSON.parse(req.body);
    expect(body).toEqual({
      preset: 'minimal',
      from: '2026-12-24T12:00:00Z',
      to: '2026-12-25T12:00:00Z'
    });
    expect(req.body).not.toContain(TOKEN);
    expect(res.stdout).not.toContain(TOKEN);
    expect(res.stderr).not.toContain(TOKEN);

    // Standard preset (includes the four heavier research parts; server resolves presets).
    res = await runCli(['preflight', '--preset', 'standard', '--from', '2026-12-22T00:00:00Z', '--to', '2026-12-22T23:59:59Z', '--json'], baseEnv, fixedNow);
    expect(res.code).toBe(0);
    body = JSON.parse(server.requests[server.requests.length - 1].body);
    expect(body).toEqual({ preset: 'standard', from: '2026-12-22T00:00:00Z', to: '2026-12-22T23:59:59Z' });

    // Custom list with research parts.
    res = await runCli([
      'preflight',
      '--preset', 'custom',
      '--parts', 'research_tool_results,research_approval_rounds',
      '--from', '2026-12-22T00:00:00Z',
      '--to', '2026-12-22T23:59:59Z',
      '--json'
    ], baseEnv, fixedNow);
    expect(res.code).toBe(0);
    body = JSON.parse(server.requests[server.requests.length - 1].body);
    expect(body).toEqual({
      preset: 'custom',
      parts: ['research_tool_results', 'research_approval_rounds'],
      from: '2026-12-22T00:00:00Z',
      to: '2026-12-22T23:59:59Z'
    });

    // Full preset, research date, content, max_mb, post selection, post types, meta keys.
    res = await runCli([
      'preflight',
      '--preset', 'full',
      '--research-date', '2026-12-22',
      '--include-content',
      '--max-mb', '40',
      '--post', '3303,3304',
      '--post', '3305',
      '--posts-in-range',
      '--post-type', 'post',
      '--post-type', 'page',
      '--meta-key', '_ep_extra',
      '--meta-key', '_ep_other',
      '--json'
    ], baseEnv, fixedNow);
    expect(res.code).toBe(0);
    body = JSON.parse(server.requests[server.requests.length - 1].body);
    expect(body).toEqual({
      preset: 'full',
      research_date: '2026-12-22',
      include_content: true,
      max_mb: 40,
      post_ids: [3303, 3304, 3305],
      include_posts_in_range: true,
      post_types: ['post', 'page'],
      meta_keys: ['_ep_extra', '_ep_other']
    });

    // --since supports other units; pull exposes the same body and Authorization header.
    res = await runCli(['pull', '--preset', 'minimal', '--since', '90m', '--json', '--out-dir', outDir], baseEnv, fixedNow);
    expect(res.code).toBe(0);
    const pullReq = server.requests[server.requests.length - 1];
    expect(pullReq.url).toBe('/wp-json/presshub-social/v1/worker/export');
    expect(JSON.parse(pullReq.body)).toEqual({
      preset: 'minimal',
      from: '2026-12-25T10:30:00Z',
      to: '2026-12-25T12:00:00Z'
    });
  });

  test('pull streams export.json and writes private files and pull.json without the token', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const exportId = 'exp-20261225-120000-abcdef';
    const doc = makeExportDoc(exportId);
    let sentBody = '';
    let calls = 0;
    const server = await useServer((req, res) => {
      calls++;
      const id = calls === 1 ? exportId : 'exp-20261225-120000-human';
      const currentDoc = makeExportDoc(id);
      if (calls === 1) sentBody = JSON.stringify(currentDoc);
      writeStreamExport(res, id, currentDoc, true);
    });
    const outDir = path.join(useTmp(), 'exports');
    const env = {
      PRESSHUB_WP_URL: server.url,
      PRESSHUB_EXPORT_PULL_TOKEN: TOKEN,
      PRESSHUB_EXPORT_DIR: outDir,
      PRESSHUB_EXPORT_TTL_HOURS: '24'
    };
    const now = new Date('2026-12-25T12:00:00Z');
    const res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--json', '--ttl-hours', '2', '--out-dir', outDir], env, now);
    expect(res.code).toBe(0);
    const output = JSON.parse(res.stdout);
    const expectedDir = path.resolve(outDir, exportId);
    const expectedFile = path.join(expectedDir, 'export.json');
    expect(output).toEqual({
      export_id: exportId,
      dir: expectedDir,
      file: expectedFile,
      status: 'complete',
      bytes: Buffer.byteLength(sentBody),
      sha256: crypto.createHash('sha256').update(sentBody).digest('hex'),
      counts: { app_log: 3 },
      cuts: [],
      problems: [],
      expires_at: new Date(now.getTime() + 2 * 3600 * 1000).toISOString()
    });
    expect(fs.readFileSync(expectedFile, 'utf8')).toBe(sentBody);
    expect(fs.readFileSync(expectedFile, 'utf8')).not.toContain(TOKEN);
    const pullJsonText = fs.readFileSync(path.join(expectedDir, 'pull.json'), 'utf8');
    expect(pullJsonText).not.toContain(TOKEN);
    const pullJson = JSON.parse(pullJsonText);
    expect(pullJson.preset).toBe('minimal');
    expect(pullJson.from).toBe('2026-12-24T12:00:00Z');
    expect(pullJson.to).toBe('2026-12-25T12:00:00Z');
    expect(pullJson.expires_at).toBe(new Date(now.getTime() + 2 * 3600 * 1000).toISOString());
    expect(pullJson.created_at).toBe(now.toISOString());
    expect(pullJson.http_status).toBe(200);
    expect(pullJson.bytes).toBe(Buffer.byteLength(sentBody));
    expect(pullJson.sha256).toBe(crypto.createHash('sha256').update(sentBody).digest('hex'));
    expect(pullJson.status).toBe('complete');
    expect(res.stdout).not.toContain(TOKEN);
    expect(res.stderr).not.toContain(TOKEN);
    if (posix) {
      expect(modeOf(expectedDir)).toBe(0o700);
      expect(modeOf(expectedFile)).toBe(0o600);
      expect(modeOf(path.join(expectedDir, 'pull.json'))).toBe(0o600);
    }
    // Human mode prints path and summary without the token.
    const human = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], env, now);
    expect(human.code).toBe(0);
    expect(human.stdout).toContain('export.json');
    expect(human.stdout).toContain('complete');
    expect(human.stdout + human.stderr).not.toContain(TOKEN);
  });

  test('pull --preflight stores preflight.json and preflight runs sweep expired folders first', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const preflightSummary = { export_id: 'exp-pre', preset: 'minimal', parts: ['app_log'], counts: { app_log: 1 }, problems: [], warnings: [], limits: { max_span_days: 31 } };
    const exportId = 'exp-20261225-120000-preflight';
    const server = await useServer((req, res) => {
      if (req.url.endsWith('/worker/export/preflight')) {
        writeJsonResponse(res, 200, preflightSummary);
      } else {
        writeStreamExport(res, exportId, makeExportDoc(exportId));
      }
    });
    const root = useTmp();
    const outDir = path.join(root, 'exports');
    fs.mkdirSync(path.join(outDir, 'exp-old-expired'), { recursive: true });
    fs.writeFileSync(path.join(outDir, 'exp-old-expired', 'pull.json'), JSON.stringify({ expires_at: '2020-01-01T00:00:00.000Z' }));
    const env = {
      PRESSHUB_WP_URL: server.url,
      PRESSHUB_EXPORT_PULL_TOKEN: TOKEN,
      PRESSHUB_EXPORT_DIR: outDir,
      PRESSHUB_EXPORT_TTL_HOURS: '24'
    };
    const now = new Date('2026-12-25T12:00:00Z');
    const res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--preflight', '--json', '--out-dir', outDir], env, now);
    expect(res.code).toBe(0);
    expect(server.requests.map((r) => r.url)).toEqual([
      '/wp-json/presshub-social/v1/worker/export/preflight',
      '/wp-json/presshub-social/v1/worker/export'
    ]);
    expect(fs.existsSync(path.join(outDir, 'exp-old-expired'))).toBe(false);
    const dir = path.resolve(outDir, exportId);
    const preflightFile = path.join(dir, 'preflight.json');
    expect(fs.existsSync(preflightFile)).toBe(true);
    expect(JSON.parse(fs.readFileSync(preflightFile, 'utf8'))).toEqual(preflightSummary);
    if (posix) expect(modeOf(preflightFile)).toBe(0o600);
    expect(fs.readFileSync(preflightFile, 'utf8')).not.toContain(TOKEN);
    // Standalone preflight prints the summary and creates no export folder.
    const outDir2 = path.join(useTmp(), 'exports2');
    const pre = await runCli(['preflight', '--preset', 'minimal', '--since', '24h', '--json', '--out-dir', outDir2], { ...env, PRESSHUB_EXPORT_DIR: outDir2 }, now);
    expect(pre.code).toBe(0);
    expect(JSON.parse(pre.stdout)).toEqual(preflightSummary);
    expect(fs.existsSync(outDir2) ? fs.readdirSync(outDir2) : []).toEqual([]);
    // Preflight failure aborts before the export request and creates no folder.
    const failing = await useServer((req, res) => writeJsonResponse(res, 400, { code: 'export_invalid_request', message: 'Bad request' }));
    const outDir3 = path.join(useTmp(), 'exports3');
    const failed = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--preflight', '--out-dir', outDir3], { ...env, PRESSHUB_WP_URL: failing.url, PRESSHUB_EXPORT_DIR: outDir3 }, now);
    expect(failed.code).not.toBe(0);
    expect(failing.requests.map((r) => r.url)).toEqual(['/wp-json/presshub-social/v1/worker/export/preflight']);
    expect(fs.existsSync(outDir3) ? fs.readdirSync(outDir3) : []).toEqual([]);
  });

  test('partial exports exit non-zero with --fail-on-partial and keep their files', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    let counter = 0;
    const server = await useServer((req, res) => {
      counter++;
      const id = `exp-partial-${counter}`;
      const doc = makeExportDoc(id, {
        status: 'partial',
        cuts: [{ part: 'app_log', reason: 'max_bytes', count: 2 }],
        problems: [{ part: 'qa_reviews', code: 'table_missing', message: 'missing' }],
        manifest: { ...makeExportDoc(id).manifest, cuts_count: 1, problems_count: 1 }
      });
      writeStreamExport(res, id, doc);
    });
    const outDir = path.join(useTmp(), 'exports');
    const env = { PRESSHUB_WP_URL: server.url, PRESSHUB_EXPORT_PULL_TOKEN: TOKEN, PRESSHUB_EXPORT_DIR: outDir };
    const ok = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--json', '--out-dir', outDir], env);
    expect(ok.code).toBe(0);
    expect(JSON.parse(ok.stdout).status).toBe('partial');
    expect(JSON.parse(ok.stdout).cuts).toEqual([{ part: 'app_log', reason: 'max_bytes', count: 2 }]);
    const failed = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--json', '--fail-on-partial', '--out-dir', outDir], env);
    expect(failed.code).not.toBe(0);
    const out = JSON.parse(failed.stdout);
    expect(out.status).toBe('partial');
    expect(fs.existsSync(out.file)).toBe(true);
  });

  test('missing token, missing URL and a --token flag fail clearly without leaking the token', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const outDir = useTmp();
    let res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], { PRESSHUB_WP_URL: 'https://example.invalid', PRESSHUB_EXPORT_DIR: outDir });
    expect(res.code).not.toBe(0);
    expect(res.stderr.toLowerCase()).toContain('token');
    expect(res.stderr).not.toContain(TOKEN);
    res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], { PRESSHUB_EXPORT_PULL_TOKEN: TOKEN, PRESSHUB_EXPORT_DIR: outDir });
    expect(res.code).not.toBe(0);
    expect(res.stderr.toLowerCase()).toContain('url');
    const server = await useServer((req, res2) => writeStreamExport(res2, 'exp-x', makeExportDoc('exp-x')));
    res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--token', TOKEN, '--out-dir', outDir], { PRESSHUB_WP_URL: server.url, PRESSHUB_EXPORT_PULL_TOKEN: TOKEN, PRESSHUB_EXPORT_DIR: outDir });
    expect(res.code).not.toBe(0);
    expect(server.requests).toHaveLength(0);
    expect(res.stdout + res.stderr).not.toContain(TOKEN);
  });

  test('non-200 responses, redirects and invalid export IDs leave no partial files', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const outDir = path.join(useTmp(), 'exports');
    const envFor = (url: string) => ({ PRESSHUB_WP_URL: url, PRESSHUB_EXPORT_PULL_TOKEN: TOKEN, PRESSHUB_EXPORT_DIR: outDir });
    const assertNoDirs = () => {
      expect(fs.existsSync(outDir) ? fs.readdirSync(outDir) : []).toEqual([]);
    };
    // 403 with a server message that echoes the token: output must redact it.
    let server = await useServer((req, res) => writeJsonResponse(res, 403, { code: 'invalid_export_token', message: `Invalid export pull token ${TOKEN}` }));
    let res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], envFor(server.url));
    expect(res.code).not.toBe(0);
    expect(res.stderr).toContain('403');
    expect(res.stderr).not.toContain(TOKEN);
    assertNoDirs();

    // 429 Retry-After is shown.
    server = await useServer((req, res2) => writeJsonResponse(res2, 429, { code: 'export_rate_limited', message: 'Too many requests' }, { 'Retry-After': '30' }));
    res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], envFor(server.url));
    expect(res.code).not.toBe(0);
    expect(res.stderr.toLowerCase()).toContain('retry');
    expect(res.stderr).toContain('30');
    assertNoDirs();

    // Redirects are not followed.
    let redirected = false;
    const redirectTarget = await useServer((req, res2) => {
      redirected = true;
      writeStreamExport(res2, 'exp-redirect', makeExportDoc('exp-redirect'));
    });
    server = await useServer((req, res) => {
      res.writeHead(302, { Location: `${redirectTarget.url}/wp-json/presshub-social/v1/worker/export` });
      res.end();
    });
    res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], envFor(server.url));
    expect(res.code).not.toBe(0);
    expect(redirected).toBe(false);
    assertNoDirs();

    // Missing header, traversal-like header, uppercase header.
    for (const badId of ['', '../escape', 'EXP-BAD', 'exp/escape', 'exp_bad']) {
      server = await useServer((req, res) => {
        const body = JSON.stringify(makeExportDoc('exp-ok'));
        res.writeHead(200, { 'Content-Type': 'application/json', ...(badId ? { 'X-PressHub-Export-Id': badId } : {}) });
        res.end(body);
      });
      res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], envFor(server.url));
      expect(res.code).not.toBe(0);
      expect(res.stderr.toLowerCase()).toContain('export id');
      assertNoDirs();
    }
    expect(fs.existsSync(path.join(outDir, '..', 'escape'))).toBe(false);
  });

  test('invalid JSON and aborted streams remove the partial export folder', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const outDir = path.join(useTmp(), 'exports');
    const envFor = (url: string) => ({ PRESSHUB_WP_URL: url, PRESSHUB_EXPORT_PULL_TOKEN: TOKEN, PRESSHUB_EXPORT_DIR: outDir });
    const assertNoDirs = () => {
      expect(fs.existsSync(outDir) ? fs.readdirSync(outDir) : []).toEqual([]);
    };
    let server = await useServer((req, res) => {
      res.writeHead(200, { 'Content-Type': 'application/json', 'X-PressHub-Export-Id': 'exp-invalid-json' });
      res.end('not json at all');
    });
    let res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], envFor(server.url));
    expect(res.code).not.toBe(0);
    expect(res.stderr.toLowerCase()).toContain('json');
    assertNoDirs();

    server = await useServer((req, res) => {
      res.writeHead(200, { 'Content-Type': 'application/json', 'X-PressHub-Export-Id': 'exp-aborted' });
      res.write('{"format":"presshub-export"');
      res.destroy();
    });
    res = await runCli(['pull', '--preset', 'minimal', '--since', '24h', '--out-dir', outDir], envFor(server.url));
    expect(res.code).not.toBe(0);
    assertNoDirs();
  });

  test('delete rejects path traversal and removes only inside the export directory', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const root = useTmp();
    const base = path.join(root, 'exports');
    const outside = path.join(root, 'outside');
    fs.mkdirSync(path.join(base, 'exp-delete-me'), { recursive: true });
    fs.writeFileSync(path.join(base, 'exp-delete-me', 'export.json'), '{}');
    fs.mkdirSync(outside, { recursive: true });
    fs.writeFileSync(path.join(outside, 'keep.txt'), 'keep');
    const env = { PRESSHUB_EXPORT_DIR: base };
    let res = await runCli(['delete', 'exp-delete-me', '--json'], env);
    expect(res.code).toBe(0);
    expect(fs.existsSync(path.join(base, 'exp-delete-me'))).toBe(false);
    expect(JSON.parse(res.stdout).deleted).toBe(true);
    for (const bad of ['../outside', 'x/../../outside', 'exp/inside', '/etc/passwd', 'EXP-BAD', '.', '..']) {
      res = await runCli(['delete', bad, '--json'], env);
      expect(res.code).not.toBe(0);
    }
    expect(fs.existsSync(path.join(outside, 'keep.txt'))).toBe(true);
  });

  test('cleanup removes expired and missing-metadata old folders, skips fresh/symlink/invalid and never escapes', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const root = useTmp();
    const base = path.join(root, 'exports');
    const outside = path.join(root, 'outside-export');
    fs.mkdirSync(base, { recursive: true });
    const now = new Date('2026-12-25T12:00:00Z');
    const mk = (name: string, pull: any | null, mtime?: Date) => {
      const dir = path.join(base, name);
      fs.mkdirSync(dir, { recursive: true });
      if (pull !== null) fs.writeFileSync(path.join(dir, 'pull.json'), typeof pull === 'string' ? pull : JSON.stringify(pull));
      if (mtime) fs.utimesSync(dir, mtime, mtime);
      return dir;
    };
    mk('exp-fresh', { expires_at: '2026-12-25T18:00:00.000Z' }, new Date('2026-12-20T00:00:00Z'));
    mk('exp-expired', { expires_at: '2026-12-25T10:00:00.000Z' });
    mk('exp-no-meta-old', null, new Date('2026-12-23T00:00:00Z'));
    mk('exp-no-meta-fresh', null, now);
    mk('exp-bad-json-old', '{bad json', new Date('2026-12-23T00:00:00Z'));
    mk('exp-empty-expires-old', { created_at: now.toISOString() }, new Date('2026-12-23T00:00:00Z'));
    fs.mkdirSync(outside, { recursive: true });
    fs.writeFileSync(path.join(outside, 'precious.txt'), 'precious');
    fs.symlinkSync(outside, path.join(base, 'exp-symlink'));
    mk('not_an_export', null, new Date('2026-12-23T00:00:00Z'));

    const env = { PRESSHUB_EXPORT_DIR: base, PRESSHUB_EXPORT_TTL_HOURS: '24' };
    const res = await runCli(['cleanup', '--json'], env, now);
    expect(res.code).toBe(0);
    const summary = JSON.parse(res.stdout);
    expect(summary.removed).toEqual(expect.arrayContaining(['exp-expired', 'exp-no-meta-old', 'exp-bad-json-old', 'exp-empty-expires-old']));
    expect(summary.removed).not.toContain('exp-fresh');
    expect(summary.removed).not.toContain('exp-no-meta-fresh');
    expect(summary.removed).not.toContain('exp-symlink');
    expect(fs.existsSync(path.join(base, 'exp-fresh'))).toBe(true);
    expect(fs.existsSync(path.join(base, 'exp-no-meta-fresh'))).toBe(true);
    expect(fs.existsSync(path.join(base, 'exp-expired'))).toBe(false);
    expect(fs.existsSync(path.join(base, 'exp-no-meta-old'))).toBe(false);
    expect(fs.existsSync(path.join(base, 'exp-bad-json-old'))).toBe(false);
    expect(fs.existsSync(path.join(base, 'exp-empty-expires-old'))).toBe(false);
    expect(fs.existsSync(path.join(base, 'exp-symlink'))).toBe(true);
    expect(fs.existsSync(path.join(outside, 'precious.txt'))).toBe(true);

    // cleanup --local works with no token or WordPress URL and sweeps the given local dir.
    const local = useTmp('presshub-local-exports-');
    fs.mkdirSync(path.join(local, 'exp-local-expired'), { recursive: true });
    fs.writeFileSync(path.join(local, 'exp-local-expired', 'pull.json'), JSON.stringify({ expires_at: '2026-12-25T10:00:00.000Z' }));
    fs.mkdirSync(path.join(local, 'exp-local-fresh'), { recursive: true });
    fs.writeFileSync(path.join(local, 'exp-local-fresh', 'pull.json'), JSON.stringify({ expires_at: '2026-12-25T18:00:00.000Z' }));
    fs.mkdirSync(path.join(local, 'exp-local-old'), { recursive: true });
    const old = new Date('2026-12-23T00:00:00Z');
    fs.utimesSync(path.join(local, 'exp-local-old'), old, old);
    const localRes = await runCli(['cleanup', '--local', local, '--json', '--ttl-hours', '24'], {}, now);
    expect(localRes.code).toBe(0);
    const localSummary = JSON.parse(localRes.stdout);
    expect(localSummary.removed).toEqual(expect.arrayContaining(['exp-local-expired', 'exp-local-old']));
    expect(fs.existsSync(path.join(local, 'exp-local-expired'))).toBe(false);
    expect(fs.existsSync(path.join(local, 'exp-local-old'))).toBe(false);
    expect(fs.existsSync(path.join(local, 'exp-local-fresh'))).toBe(true);
  });

  test('usage/help and unknown flags fail without printing a token', async () => {
    expect(cliMod).toBeTruthy();
    if (!cliMod) return;
    const help = await runCli(['--help'], {});
    expect(help.code).toBe(0);
    expect(help.stdout).toContain('pull');
    expect(help.stdout).toContain('cleanup --local');
    const bad = await runCli(['pull', '--bogus-flag', TOKEN], { PRESSHUB_EXPORT_PULL_TOKEN: TOKEN });
    expect(bad.code).not.toBe(0);
    expect(bad.stderr).not.toContain(TOKEN);
    const badSince = await runCli(['pull', '--since', 'not-a-span'], { PRESSHUB_EXPORT_PULL_TOKEN: TOKEN, PRESSHUB_WP_URL: 'https://example.invalid' });
    expect(badSince.code).not.toBe(0);
    const both = await runCli(['pull', '--since', '24h', '--from', '2026-12-22T00:00:00Z', '--to', '2026-12-22T23:59:59Z'], { PRESSHUB_EXPORT_PULL_TOKEN: TOKEN, PRESSHUB_WP_URL: 'https://example.invalid' });
    expect(both.code).not.toBe(0);
  });
});
