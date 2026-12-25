import { ExportPullError, validateExportId } from './storage';

export const EXPORT_ENDPOINT_PATH = '/wp-json/presshub-social/v1/worker/export';
export const EXPORT_PREFLIGHT_ENDPOINT_PATH = `${EXPORT_ENDPOINT_PATH}/preflight`;
export const DEFAULT_EXPORT_DIR = '/home/presshub/presshub-exports';
export const DEFAULT_EXPORT_TTL_HOURS = 24;
export const MIN_EXPORT_TTL_HOURS = 1;
export const MAX_EXPORT_TTL_HOURS = 168;
export const EXPORT_PRESETS = ['minimal', 'standard', 'full', 'custom'] as const;
export type ExportPreset = (typeof EXPORT_PRESETS)[number];

export interface ExportRequestBody {
  preset: string;
  parts?: string[];
  from?: string;
  to?: string;
  research_date?: string;
  include_content?: boolean;
  post_ids?: number[];
  include_posts_in_range?: boolean;
  post_types?: string[];
  meta_keys?: string[];
  max_mb?: number;
}

export interface PullRequestOptions {
  preset?: string;
  parts?: string[];
  from?: string;
  to?: string;
  since?: string;
  researchDate?: string;
  includeContent?: boolean;
  postIds?: number[];
  includePostsInRange?: boolean;
  postTypes?: string[];
  metaKeys?: string[];
  maxMb?: number;
}

export interface PullDownloadResponse {
  exportId: string;
  response: Awaited<ReturnType<typeof fetch>>;
}

const UTC_ISO_SECONDS = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/;
const RESEARCH_DATE = /^\d{4}-\d{2}-\d{2}$/;

export function formatUtcSeconds(date: Date): string {
  return new Date(Math.floor(date.getTime() / 1000) * 1000).toISOString().replace(/\.\d{3}Z$/, 'Z');
}

export function parseSince(since: string): number {
  const match = /^(\d+)([smhd])$/i.exec(String(since).trim());
  if (!match) {
    throw new ExportPullError('--since must be a positive duration such as 30m, 24h or 7d.', 'export_invalid_args');
  }
  const amount = parseInt(match[1], 10);
  if (!Number.isFinite(amount) || amount <= 0) {
    throw new ExportPullError('--since must be a positive duration such as 30m, 24h or 7d.', 'export_invalid_args');
  }
  const unit = match[2].toLowerCase();
  const multiplier = unit === 's' ? 1 : unit === 'm' ? 60 : unit === 'h' ? 3600 : 86400;
  return amount * multiplier * 1000;
}

function validateUtcTimestamp(value: string, flag: string): string {
  if (!UTC_ISO_SECONDS.test(value)) {
    throw new ExportPullError(`${flag} must be UTC ISO-8601 (YYYY-MM-DDTHH:MM:SSZ).`, 'export_invalid_args');
  }
  const parsed = Date.parse(value);
  if (!Number.isFinite(parsed) || new Date(parsed).toISOString().slice(0, 19) + 'Z' !== value) {
    throw new ExportPullError(`${flag} must be a valid UTC date and time.`, 'export_invalid_args');
  }
  return value;
}

export function isValidResearchDate(value: string): boolean {
  if (!RESEARCH_DATE.test(value)) {
    return false;
  }
  const parsed = Date.parse(`${value}T00:00:00Z`);
  if (!Number.isFinite(parsed)) {
    return false;
  }
  return new Date(parsed).toISOString().slice(0, 10) === value;
}

/**
 * Build the pull-API request body from CLI options. Only fields that were chosen
 * are included so preset defaults apply on WordPress (include_content on full).
 */
export function buildRequestPayload(options: PullRequestOptions, now: Date): ExportRequestBody {
  const preset = (options.preset ?? (options.parts && options.parts.length > 0 ? 'custom' : 'minimal')).trim();
  if (!(EXPORT_PRESETS as readonly string[]).includes(preset)) {
    throw new ExportPullError('Choose a valid preset: minimal, standard, full or custom.', 'export_invalid_args');
  }
  const body: ExportRequestBody = { preset };

  if (options.parts && options.parts.length > 0) {
    body.parts = options.parts;
  }
  if (options.researchDate) {
    if (options.since || options.from || options.to) {
      throw new ExportPullError('Use --research-date on its own; do not combine it with --since, --from or --to.', 'export_invalid_args');
    }
    if (!isValidResearchDate(options.researchDate)) {
      throw new ExportPullError('--research-date must be a valid date (YYYY-MM-DD).', 'export_invalid_args');
    }
    body.research_date = options.researchDate;
  } else if (options.since) {
    if (options.from || options.to) {
      throw new ExportPullError('Use either --since or --from/--to, not both.', 'export_invalid_args');
    }
    const span = parseSince(options.since);
    const to = new Date(Math.floor(now.getTime() / 1000) * 1000);
    const from = new Date(to.getTime() - span);
    body.from = formatUtcSeconds(from);
    body.to = formatUtcSeconds(to);
  } else if (options.from || options.to) {
    if (!options.from || !options.to) {
      throw new ExportPullError('Both --from and --to are required together.', 'export_invalid_args');
    }
    body.from = validateUtcTimestamp(options.from, '--from');
    body.to = validateUtcTimestamp(options.to, '--to');
    if (Date.parse(body.to) < Date.parse(body.from)) {
      throw new ExportPullError('--to must be after --from.', 'export_invalid_args');
    }
  } else {
    throw new ExportPullError('Choose a period: --since 24h, or --from and --to, or --research-date.', 'export_invalid_args');
  }

  if (options.includeContent) {
    body.include_content = true;
  }
  if (options.postIds && options.postIds.length > 0) {
    body.post_ids = options.postIds;
  }
  if (options.includePostsInRange) {
    body.include_posts_in_range = true;
  }
  if (options.postTypes && options.postTypes.length > 0) {
    body.post_types = options.postTypes;
  }
  if (options.metaKeys && options.metaKeys.length > 0) {
    body.meta_keys = options.metaKeys;
  }
  if (options.maxMb !== undefined) {
    body.max_mb = options.maxMb;
  }
  return body;
}

/** Redact the export token and any ph_exp_ token-like strings from text. */
export function redactSecrets(text: string, token: string): string {
  let out = String(text ?? '');
  const cleanToken = String(token ?? '').trim();
  if (cleanToken) {
    out = out.split(cleanToken).join('[redacted]');
  }
  return out.replace(/ph_exp_[A-Za-z0-9_-]+/g, '[redacted]');
}

/** Recursively redact the token and ph_exp_ strings from JSON-like values before output or storage. */
export function scrubSecretsDeep<T>(value: T, token: string): T {
  if (typeof value === 'string') {
    return redactSecrets(value, token) as unknown as T;
  }
  if (Array.isArray(value)) {
    return value.map((item) => scrubSecretsDeep(item, token)) as unknown as T;
  }
  if (value && typeof value === 'object') {
    const out: Record<string, unknown> = {};
    for (const [key, item] of Object.entries(value as Record<string, unknown>)) {
      out[key] = scrubSecretsDeep(item, token);
    }
    return out as T;
  }
  return value;
}

function isOkResponse(resp: any): boolean {
  if (typeof resp?.ok === 'boolean') {
    return resp.ok;
  }
  const status = Number(resp?.status ?? 0);
  return status >= 200 && status < 300;
}

function getResponseHeader(resp: any, name: string): string | null {
  const headers = resp && resp.headers;
  if (!headers) {
    return null;
  }
  if (typeof headers.get === 'function') {
    const value = headers.get(name);
    return value === null || value === undefined ? null : String(value);
  }
  const wanted = name.toLowerCase();
  for (const key of Object.keys(headers)) {
    if (key.toLowerCase() === wanted) {
      return String(headers[key]);
    }
  }
  return null;
}

export interface ExportPullClientOptions {
  wpUrl: string;
  token: string;
  fetchFn?: typeof fetch;
}

/**
 * Client for the WordPress export pull API. The token is sent only in the
 * Authorization header and never appears in errors, URLs or request bodies.
 */
export class ExportPullClient {
  private readonly baseUrl: string;
  private readonly token: string;
  private readonly fetchFn: typeof fetch;

  constructor(options: ExportPullClientOptions) {
    const wpUrl = String(options.wpUrl ?? '').trim().replace(/\/+$/, '');
    const token = String(options.token ?? '').trim();
    if (!wpUrl) {
      throw new ExportPullError('PRESSHUB_WP_URL is not set in the environment or .env file.', 'export_config');
    }
    if (!token) {
      throw new ExportPullError('PRESSHUB_EXPORT_PULL_TOKEN is not set in the environment or .env file.', 'export_config');
    }
    const fetchFn = options.fetchFn || (typeof fetch === 'function' ? fetch : undefined);
    if (typeof fetchFn !== 'function') {
      throw new ExportPullError('No fetch implementation is available.', 'export_config');
    }
    this.baseUrl = wpUrl;
    this.token = token;
    this.fetchFn = fetchFn;
  }

  public async preflight(body: ExportRequestBody): Promise<Record<string, any>> {
    const resp = await this.dispatch(EXPORT_PREFLIGHT_ENDPOINT_PATH, body);
    if (!isOkResponse(resp) || resp.status !== 200) {
      throw await this.httpError(resp);
    }
    let text: string;
    try {
      text = await resp.text();
    } catch {
      throw new ExportPullError('Could not read the preflight response.', 'export_invalid_response');
    }
    let parsed: any;
    try {
      parsed = JSON.parse(text);
    } catch {
      throw new ExportPullError('The preflight response was not valid JSON.', 'export_invalid_response');
    }
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
      throw new ExportPullError('The preflight response was not a JSON object.', 'export_invalid_response');
    }
    return parsed;
  }

  public async pull(body: ExportRequestBody): Promise<PullDownloadResponse> {
    const resp = await this.dispatch(EXPORT_ENDPOINT_PATH, body);
    if (!isOkResponse(resp) || resp.status !== 200) {
      throw await this.httpError(resp);
    }
    const exportId = String(getResponseHeader(resp, 'x-presshub-export-id') ?? '').trim();
    try {
      validateExportId(exportId);
    } catch {
      try {
        if (resp.body && typeof (resp.body as any).cancel === 'function') {
          await (resp.body as any).cancel();
        }
      } catch {
        // ignore cancel errors
      }
      throw new ExportPullError('The export response is missing a valid X-PressHub-Export-Id header.', 'export_invalid_id');
    }
    return { exportId, response: resp };
  }

  private async dispatch(path: string, body: ExportRequestBody): Promise<Awaited<ReturnType<typeof fetch>>> {
    const init: RequestInit = {
      method: 'POST',
      redirect: 'error',
      headers: {
        Authorization: `Bearer ${this.token}`,
        Accept: 'application/json',
        'Content-Type': 'application/json'
      },
      body: JSON.stringify(body)
    };
    try {
      return await this.fetchFn(`${this.baseUrl}${path}`, init);
    } catch (err: any) {
      const message = err && err.message ? String(err.message) : String(err);
      throw new ExportPullError(`Export request failed: ${redactSecrets(message, this.token)}`, 'export_network_error');
    }
  }

  private async httpError(resp: Awaited<ReturnType<typeof fetch>>): Promise<ExportPullError> {
    let text = '';
    try {
      text = await resp.text();
    } catch {
      // ignore body read errors
    }
    let code = '';
    let message = text;
    try {
      const parsed = JSON.parse(text);
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
        code = String(parsed.code ?? parsed.error ?? '');
        const dataMessage = parsed.data && typeof parsed.data === 'object' ? parsed.data.message : '';
        message = String(parsed.message ?? dataMessage ?? parsed.error ?? text);
      }
    } catch {
      // keep raw text
    }
    const retryAfter = getResponseHeader(resp, 'retry-after');
    const clean = redactSecrets(message || `HTTP ${resp.status}`, this.token).slice(0, 500);
    let out = `Export request failed (HTTP ${resp.status})`;
    if (clean) {
      out += `: ${clean}`;
    }
    if (retryAfter) {
      out += ` (Retry-After: ${retryAfter})`;
    }
    return new ExportPullError(out, code || 'export_http_error', resp.status);
  }
}
