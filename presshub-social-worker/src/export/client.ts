import crypto from 'crypto';
import fs from 'fs';
import http from 'http';
import https from 'https';
import path from 'path';
import { URL } from 'url';

export const DEFAULT_EXPORT_DIR = '/home/presshub/presshub-exports';
export const DEFAULT_EXPORT_TTL_HOURS = 24;
export const MIN_EXPORT_TTL_HOURS = 1;
export const MAX_EXPORT_TTL_HOURS = 168;
export const EXPORT_ID_PATTERN = /^[a-z0-9-]+$/;
export const VALID_PRESETS = ['minimal', 'standard', 'full', 'custom'] as const;

export class ExportCliError extends Error {
  public readonly status?: number;
  public readonly code?: string;
  public readonly retryAfter?: string;

  constructor(message: string, options: { status?: number; code?: string; retryAfter?: string } = {}) {
    super(message);
    this.name = 'ExportCliError';
    this.status = options.status;
    this.code = options.code;
    this.retryAfter = options.retryAfter;
  }
}

export interface ExportPeriodOptions {
  preset?: string;
  parts?: string[];
  from?: string;
  to?: string;
  since?: string;
  researchDate?: string;
  postIds?: number[];
  includePostsInRange?: boolean;
  postTypes?: string[];
  metaKeys?: string[];
  includeContent?: boolean;
  maxMb?: number;
}

export interface PullOptions {
  baseDir: string;
  ttlHours: number;
  now: Date;
  preflightSummary?: unknown;
}

export interface PullResult {
  export_id: string;
  dir: string;
  file: string;
  status: string;
  bytes: number;
  sha256: string;
  counts: Record<string, unknown>;
  cuts: unknown[];
  problems: unknown[];
  expires_at: string;
}

export interface CleanupResult {
  dir: string;
  removed: string[];
  kept: string[];
  skipped: string[];
}

export interface DeleteResult {
  export_id: string;
  dir: string;
  deleted: boolean;
}

export function redactToken(text: string, token?: string): string {
  if (!token) {
    return text;
  }
  const safe = token.trim();
  if (!safe) {
    return text;
  }
  return String(text).split(safe).join('[redacted]');
}

export function validateExportId(exportId: string): boolean {
  return typeof exportId === 'string' && exportId.length > 0 && exportId.length <= 128 && EXPORT_ID_PATTERN.test(exportId);
}

/** Resolve `name` under `baseDir` and refuse any path that escapes it. */
export function resolveWithinBase(baseDir: string, name: string): string {
  if (!validateExportId(name)) {
    throw new ExportCliError('Invalid export ID.');
  }
  const base = path.resolve(baseDir);
  const target = path.resolve(base, name);
  if (target === base || !target.startsWith(base + path.sep)) {
    throw new ExportCliError('Refusing a path outside the export directory.');
  }
  return target;
}

export function formatUtcSeconds(date: Date): string {
  return date.toISOString().replace(/\.\d{3}Z$/, 'Z');
}

export function parseSinceSpan(span: string, now: Date): { from: string; to: string } {
  const match = /^(\d+)([smhd])$/.exec(String(span).trim());
  if (!match) {
    throw new ExportCliError('Invalid --since value. Use a span like 30m, 12h, 24h or 7d.');
  }
  const amount = parseInt(match[1], 10);
  if (!Number.isFinite(amount) || amount <= 0) {
    throw new ExportCliError('Invalid --since value. Use a positive span like 30m, 12h, 24h or 7d.');
  }
  const unit = match[2];
  const multiplier = unit === 's' ? 1000 : unit === 'm' ? 60 * 1000 : unit === 'h' ? 3600 * 1000 : 24 * 3600 * 1000;
  return {
    from: formatUtcSeconds(new Date(now.getTime() - amount * multiplier)),
    to: formatUtcSeconds(now)
  };
}

/** Build the WordPress /worker/export request body from CLI flags. Token is never part of it. */
export function buildRequestBody(options: ExportPeriodOptions, now: Date): Record<string, unknown> {
  const body: Record<string, unknown> = {};
  let preset = options.preset;
  if (!preset && options.parts && options.parts.length > 0) {
    preset = 'custom';
  }
  if (preset !== undefined) {
    if (!(VALID_PRESETS as readonly string[]).includes(preset)) {
      throw new ExportCliError('Invalid --preset value. Use minimal, standard, full or custom.');
    }
    body.preset = preset;
  }
  if (options.parts && options.parts.length > 0) {
    body.parts = [...options.parts];
  }
  if (options.researchDate !== undefined && options.researchDate !== '') {
    if (options.since || options.from || options.to) {
      throw new ExportCliError('Use either --research-date or --since/--from/--to, not both.');
    }
    body.research_date = options.researchDate;
  } else if (options.since !== undefined) {
    if (options.from !== undefined || options.to !== undefined) {
      throw new ExportCliError('Use either --since or --from/--to, not both.');
    }
    const span = parseSinceSpan(options.since, now);
    body.from = span.from;
    body.to = span.to;
  } else if (options.from !== undefined || options.to !== undefined) {
    if (!options.from || !options.to) {
      throw new ExportCliError('Both --from and --to are required together.');
    }
    body.from = options.from;
    body.to = options.to;
  } else {
    throw new ExportCliError('Specify a period with --since, --from/--to or --research-date.');
  }
  if (options.includeContent) {
    body.include_content = true;
  }
  if (options.postIds && options.postIds.length > 0) {
    body.post_ids = [...options.postIds];
  }
  if (options.includePostsInRange) {
    body.include_posts_in_range = true;
  }
  if (options.postTypes && options.postTypes.length > 0) {
    body.post_types = [...options.postTypes];
  }
  if (options.metaKeys && options.metaKeys.length > 0) {
    body.meta_keys = [...options.metaKeys];
  }
  if (options.maxMb !== undefined) {
    body.max_mb = options.maxMb;
  }
  return body;
}

interface HttpResponse {
  status: number;
  headers: http.IncomingHttpHeaders;
  res: http.IncomingMessage;
}

interface ClientOptions {
  wpUrl: string;
  token: string;
  timeoutMs?: number;
}

function normalizeBaseUrl(wpUrl: string): string {
  const trimmed = String(wpUrl || '').trim().replace(/\/+$/, '');
  if (!trimmed) {
    throw new ExportCliError('PRESSHUB_WP_URL is not set. Set it in the worker .env file.');
  }
  let parsed: URL;
  try {
    parsed = new URL(trimmed);
  } catch {
    throw new ExportCliError('PRESSHUB_WP_URL is not a valid URL.');
  }
  if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
    throw new ExportCliError('PRESSHUB_WP_URL must use http:// or https://.');
  }
  return trimmed;
}

export class ExportPullClient {
  private readonly baseUrl: string;
  private readonly token: string;
  private readonly timeoutMs: number;

  constructor(options: ClientOptions) {
    this.baseUrl = normalizeBaseUrl(options.wpUrl);
    this.token = String(options.token || '').trim();
    if (!this.token) {
      throw new ExportCliError('PRESSHUB_EXPORT_PULL_TOKEN is not set. Add the export pull token to the worker .env file (not PRESSHUB_WORKER_SECRET).');
    }
    this.timeoutMs = options.timeoutMs || 10 * 60 * 1000;
  }

  private authHeaders(payload?: string): Record<string, string> {
    const headers: Record<string, string> = {
      Authorization: `Bearer ${this.token}`,
      Accept: 'application/json'
    };
    if (payload !== undefined) {
      headers['Content-Type'] = 'application/json; charset=utf-8';
      headers['Content-Length'] = String(Buffer.byteLength(payload));
    }
    return headers;
  }

  private openRequest(route: string, payload: string): Promise<HttpResponse> {
    const url = new URL(this.baseUrl + route);
    const lib = url.protocol === 'https:' ? https : http;
    return new Promise<HttpResponse>((resolve, reject) => {
      const req = lib.request(
        {
          protocol: url.protocol,
          hostname: url.hostname,
          port: url.port || undefined,
          path: url.pathname + url.search,
          method: 'POST',
          headers: this.authHeaders(payload),
          timeout: this.timeoutMs
        },
        (res) => resolve({ status: res.statusCode || 0, headers: res.headers, res })
      );
      req.on('timeout', () => {
        req.destroy(new ExportCliError('The export pull request timed out.'));
      });
      req.on('error', (err) => {
        reject(new ExportCliError(`Export pull request failed: ${redactToken(err.message, this.token)}`));
      });
      req.write(payload);
      req.end();
    });
  }

  private async readBody(res: http.IncomingMessage, maxBytes: number): Promise<string> {
    return new Promise<string>((resolve, reject) => {
      const chunks: Buffer[] = [];
      let total = 0;
      res.on('data', (chunk: Buffer) => {
        total += chunk.length;
        if (total > maxBytes) {
          res.destroy();
          reject(new ExportCliError('Response from WordPress is too large.'));
          return;
        }
        chunks.push(Buffer.from(chunk));
      });
      res.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
      res.on('aborted', () => reject(new ExportCliError('Response from WordPress was aborted.')));
      res.on('error', (err) => reject(new ExportCliError(`Response error: ${redactToken(err.message, this.token)}`)));
    });
  }

  private async throwHttpError(res: http.IncomingMessage, status: number, headers: http.IncomingHttpHeaders): Promise<never> {
    let text = '';
    try {
      text = await this.readBody(res, 64 * 1024);
    } catch {
      text = '';
    }
    let code = '';
    let message = '';
    try {
      const parsed = JSON.parse(text);
      if (parsed && typeof parsed === 'object') {
        code = typeof parsed.code === 'string' ? parsed.code : '';
        message = typeof parsed.message === 'string' ? parsed.message : '';
      }
    } catch {
      message = text.trim().slice(0, 200);
    }
    const retryRaw = headers['retry-after'];
    const retryAfter = Array.isArray(retryRaw) ? String(retryRaw[0]) : retryRaw !== undefined ? String(retryRaw) : '';
    const parts = [`WordPress refused the export (HTTP ${status})`];
    if (code) parts.push(code);
    if (message) parts.push(message);
    let full = parts.join(': ');
    if (retryAfter) {
      full += `. Retry after ${retryAfter} seconds.`;
    }
    throw new ExportCliError(redactToken(full, this.token), { status, code, retryAfter });
  }

  public async preflight(body: Record<string, unknown>): Promise<unknown> {
    const payload = JSON.stringify(body);
    const response = await this.openRequest('/wp-json/presshub-social/v1/worker/export/preflight', payload);
    if (response.status !== 200) {
      await this.throwHttpError(response.res, response.status, response.headers);
    }
    let text: string;
    try {
      text = await this.readBody(response.res, 4 * 1024 * 1024);
    } catch (err) {
      throw new ExportCliError(redactToken((err as Error).message, this.token));
    }
    let parsed: unknown;
    try {
      parsed = JSON.parse(text);
    } catch {
      throw new ExportCliError('WordPress returned invalid JSON for the preflight response.');
    }
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
      throw new ExportCliError('WordPress returned an invalid preflight response (expected a JSON object).');
    }
    return parsed;
  }

  public async pull(body: Record<string, unknown>, options: PullOptions): Promise<PullResult> {
    const payload = JSON.stringify(body);
    const response = await this.openRequest('/wp-json/presshub-social/v1/worker/export', payload);
    if (response.status !== 200) {
      await this.throwHttpError(response.res, response.status, response.headers);
    }
    const header = response.headers['x-presshub-export-id'];
    const exportId = Array.isArray(header) ? String(header[0] || '').trim() : String(header || '').trim();
    if (!validateExportId(exportId)) {
      response.res.destroy();
      throw new ExportCliError('Missing or invalid export ID in the X-PressHub-Export-Id header from WordPress.');
    }
    const baseDir = path.resolve(options.baseDir);
    const dir = resolveWithinBase(baseDir, exportId);
    const baseExisted = fs.existsSync(baseDir);
    if (fs.existsSync(dir)) {
      response.res.destroy();
      throw new ExportCliError(`Export folder already exists: ${exportId}`);
    }
    fs.mkdirSync(baseDir, { recursive: true, mode: 0o700 });
    fs.mkdirSync(dir, { mode: 0o700 });
    if (process.platform !== 'win32') {
      fs.chmodSync(dir, 0o700);
    }
    const file = path.join(dir, 'export.json');
    let fd: number | null = null;
    try {
      fd = fs.openSync(file, 'wx', 0o600);
      if (process.platform !== 'win32') {
        fs.fchmodSync(fd, 0o600);
      }
      const hash = crypto.createHash('sha256');
      let bytes = 0;
      await new Promise<void>((resolve, reject) => {
        response.res.on('data', (chunk: Buffer) => {
          try {
            const buf = Buffer.from(chunk);
            fs.writeSync(fd as number, buf);
            hash.update(buf);
            bytes += buf.length;
          } catch (err) {
            response.res.destroy();
            reject(new ExportCliError(`Could not write the export file: ${(err as Error).message}`));
          }
        });
        response.res.on('end', () => resolve());
        response.res.on('aborted', () => reject(new ExportCliError('The export stream was aborted.')));
        response.res.on('error', (err) => reject(new ExportCliError(`The export stream failed: ${redactToken(err.message, this.token)}`)));
      });
      fs.closeSync(fd);
      fd = null;
      if (process.platform !== 'win32') {
        fs.chmodSync(file, 0o600);
      }
      const text = fs.readFileSync(file, 'utf8');
      let doc: any;
      try {
        doc = JSON.parse(text);
      } catch {
        throw new ExportCliError('WordPress returned invalid JSON in the export response.');
      }
      if (!doc || typeof doc !== 'object' || Array.isArray(doc)) {
        throw new ExportCliError('WordPress returned an invalid export document (expected a JSON object).');
      }
      const status = typeof doc.status === 'string' && doc.status ? doc.status : 'complete';
      const manifest = doc.manifest && typeof doc.manifest === 'object' && !Array.isArray(doc.manifest) ? doc.manifest : {};
      const counts = manifest.counts && typeof manifest.counts === 'object' && !Array.isArray(manifest.counts) ? manifest.counts : {};
      const cuts = Array.isArray(doc.cuts) ? doc.cuts : [];
      const problems = Array.isArray(doc.problems) ? doc.problems : [];
      const sha256 = hash.digest('hex');
      const createdAt = options.now.toISOString();
      const expiresAt = new Date(options.now.getTime() + options.ttlHours * 3600 * 1000).toISOString();
      const pullJson = {
        ...body,
        export_id: exportId,
        created_at: createdAt,
        expires_at: expiresAt,
        http_status: 200,
        bytes,
        sha256,
        status,
        counts,
        cuts,
        problems
      };
      this.writePrivateJson(path.join(dir, 'pull.json'), pullJson);
      if (options.preflightSummary !== undefined) {
        this.writePrivateJson(path.join(dir, 'preflight.json'), options.preflightSummary);
      }
      return {
        export_id: exportId,
        dir,
        file,
        status,
        bytes,
        sha256,
        counts,
        cuts,
        problems,
        expires_at: expiresAt
      };
    } catch (err) {
      if (fd !== null) {
        try {
          fs.closeSync(fd);
        } catch {}
      }
      try {
        response.res.destroy();
      } catch {}
      try {
        fs.rmSync(dir, { recursive: true, force: true });
      } catch {}
      if (!baseExisted) {
        try {
          if (fs.existsSync(baseDir) && fs.readdirSync(baseDir).length === 0) {
            fs.rmdirSync(baseDir);
          }
        } catch {}
      }
      const message = err instanceof ExportCliError ? err.message : (err as Error)?.message || String(err);
      throw new ExportCliError(redactToken(message, this.token));
    }
  }

  private writePrivateJson(file: string, data: unknown): void {
    const text = JSON.stringify(data, null, 2) + '\n';
    fs.writeFileSync(file, text, { encoding: 'utf8', mode: 0o600, flag: 'wx' });
    if (process.platform !== 'win32') {
      fs.chmodSync(file, 0o600);
    }
  }
}

function parseExpiresAt(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) {
    return value < 1e12 ? value * 1000 : value;
  }
  if (typeof value === 'string' && value.trim() !== '') {
    const asNumber = Number(value);
    if (Number.isFinite(asNumber) && /^\d+(?:\.\d+)?$/.test(value.trim())) {
      return asNumber < 1e12 ? asNumber * 1000 : asNumber;
    }
    const parsed = Date.parse(value);
    if (Number.isFinite(parsed)) {
      return parsed;
    }
  }
  return null;
}

/** Whether an export folder has expired; missing/invalid metadata falls back to folder mtime + TTL. */
export function isExportExpired(folder: string, ttlHours: number, now: Date): boolean {
  const ttlMs = ttlHours * 3600 * 1000;
  const pullFile = path.join(folder, 'pull.json');
  if (fs.existsSync(pullFile)) {
    try {
      const parsed = JSON.parse(fs.readFileSync(pullFile, 'utf8'));
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
        const expiresMs = parseExpiresAt(parsed.expires_at);
        if (expiresMs !== null) {
          return now.getTime() >= expiresMs;
        }
      }
    } catch {
      // Invalid metadata falls through to the folder mtime rule.
    }
  }
  try {
    const stat = fs.statSync(folder);
    return now.getTime() >= stat.mtimeMs + ttlMs;
  } catch {
    return false;
  }
}

/** Remove expired export folders inside one directory; never follows symlinks or escapes it. */
export function cleanupDirectory(dir: string, ttlHours: number, now: Date): CleanupResult {
  const base = path.resolve(dir);
  const result: CleanupResult = { dir: base, removed: [], kept: [], skipped: [] };
  if (!fs.existsSync(base)) {
    return result;
  }
  const baseStat = fs.statSync(base);
  if (!baseStat.isDirectory()) {
    throw new ExportCliError('Cleanup directory is not a directory.');
  }
  for (const entry of fs.readdirSync(base, { withFileTypes: true })) {
    const name = entry.name;
    if (!validateExportId(name)) {
      result.skipped.push(name);
      continue;
    }
    const target = resolveWithinBase(base, name);
    let stat: fs.Stats;
    try {
      stat = fs.lstatSync(target);
    } catch {
      continue;
    }
    if (stat.isSymbolicLink() || !stat.isDirectory()) {
      result.skipped.push(name);
      continue;
    }
    if (isExportExpired(target, ttlHours, now)) {
      fs.rmSync(target, { recursive: true, force: true });
      result.removed.push(name);
    } else {
      result.kept.push(name);
    }
  }
  return result;
}

export function deleteExport(baseDir: string, exportId: string): DeleteResult {
  const base = path.resolve(baseDir);
  const target = resolveWithinBase(base, exportId);
  if (!fs.existsSync(target)) {
    throw new ExportCliError(`Export not found: ${exportId}`);
  }
  const stat = fs.lstatSync(target);
  if (stat.isSymbolicLink() || !stat.isDirectory()) {
    throw new ExportCliError('Refusing to delete a path that is not an export directory.');
  }
  fs.rmSync(target, { recursive: true, force: true });
  return { export_id: exportId, dir: target, deleted: true };
}

export function sanitizeText(text: string, token?: string): string {
  return redactToken(text, token);
}
