import fs from 'fs';
import path from 'path';
import { loadEnv } from '../config';
import {
  DEFAULT_EXPORT_DIR,
  DEFAULT_EXPORT_TTL_HOURS,
  EXPORT_PRESETS,
  MAX_EXPORT_TTL_HOURS,
  MIN_EXPORT_TTL_HOURS,
  ExportPullClient,
  buildRequestPayload,
  redactSecrets,
  scrubSecretsDeep,
  type PullRequestOptions
} from '../export/client';
import {
  ExportPullError,
  cleanupExports,
  createExportDir,
  deleteExportDir,
  streamResponseToFile,
  writeJsonPrivate
} from '../export/storage';

export interface CliDependencies {
  env?: Record<string, string | undefined>;
  fetchFn?: typeof fetch;
  now?: () => Date;
  stdout?: (text: string) => void;
  stderr?: (text: string) => void;
}

type CliCommand = 'pull' | 'preflight' | 'delete' | 'cleanup' | 'help';

export interface ParsedCliOptions {
  command: CliCommand;
  request: PullRequestOptions;
  outDir?: string;
  ttlHours?: number;
  json: boolean;
  preflight: boolean;
  failOnPartial: boolean;
  local?: string;
  exportId?: string;
}

const USAGE = [
  'Usage: npm run export -- <command> [options]',
  '',
  'Commands:',
  '  pull      Pull an export from WordPress into the export folder',
  '  preflight Check what an export would include without downloading it',
  '  delete    Delete one export folder by its export ID',
  '  cleanup   Remove expired export folders (or --local <dir> for a local copy)',
  '',
  'Options:',
  '  --preset minimal|standard|full|custom  Preset (default minimal)',
  '  --parts p1,p2                          Part list; selects custom when no preset is given',
  '  --since 30m|24h|7d                     Period ending now (UTC; s/m/h/d units)',
  '  --from ISO --to ISO                    Exact UTC period (YYYY-MM-DDTHH:MM:SSZ)',
  '  --research-date YYYY-MM-DD             Whole research day',
  '  --post 3303,3400                       Post IDs (repeatable or comma-separated)',
  '  --posts-in-range                       Include posts dated/changed in the period',
  '  --post-type post,page                  Post types for --posts-in-range (repeatable)',
  '  --meta-key _key                        Extra post meta key (repeatable)',
  '  --include-content                      Include prompt/response text (default off unless Full)',
  '  --max-mb 25                            Lower per-request size cap',
  '  --preflight                            Run preflight before a pull and save preflight.json',
  '  --fail-on-partial                      Exit non-zero when status is not complete',
  '  --out-dir <dir>                        Export folder (default PRESSHUB_EXPORT_DIR)',
  '  --ttl-hours 1..168                     Expiry for new exports / cleanup cutoff',
  '  --local <dir>                          Clean a local export copy (cleanup only)',
  '  --json                                 Machine-readable output',
  '',
  'The export pull token is read only from PRESSHUB_EXPORT_PULL_TOKEN in the environment or .env; there is no --token flag.',
  ''
].join('\n');

function takeValue(argv: string[], index: number, name: string, inline: string | undefined): { value: string; next: number } {
  if (inline !== undefined) {
    if (inline === '') {
      throw new ExportPullError(`Option ${name} requires a value.`, 'export_invalid_args');
    }
    return { value: inline, next: index + 1 };
  }
  const nextValue = argv[index + 1];
  if (nextValue === undefined || nextValue.startsWith('--')) {
    throw new ExportPullError(`Option ${name} requires a value.`, 'export_invalid_args');
  }
  return { value: nextValue, next: index + 2 };
}

function splitList(value: string): string[] {
  return value.split(',').map((item) => item.trim()).filter((item) => item.length > 0);
}

function parsePostValue(value: string): number[] {
  const parts = value.split(/[\s,]+/).map((item) => item.trim()).filter((item) => item.length > 0);
  if (parts.length === 0) {
    throw new ExportPullError('Invalid --post value: use positive whole post IDs.', 'export_invalid_args');
  }
  const ids: number[] = [];
  for (const part of parts) {
    if (!/^\d+$/.test(part)) {
      throw new ExportPullError('Invalid --post value: use positive whole post IDs.', 'export_invalid_args');
    }
    const id = Number(part);
    if (!Number.isSafeInteger(id) || id <= 0) {
      throw new ExportPullError('Invalid --post value: use positive whole post IDs.', 'export_invalid_args');
    }
    if (!ids.includes(id)) {
      ids.push(id);
    }
  }
  return ids;
}

function parsePositiveInt(value: string, name: string): number {
  if (!/^\d+$/.test(value)) {
    throw new ExportPullError(`${name} must be a whole number.`, 'export_invalid_args');
  }
  const parsed = Number(value);
  if (!Number.isSafeInteger(parsed) || parsed <= 0) {
    throw new ExportPullError(`${name} must be a positive whole number.`, 'export_invalid_args');
  }
  return parsed;
}

function parseTtlHours(value: string): number {
  if (!/^\d+$/.test(value)) {
    throw new ExportPullError(`--ttl-hours must be a whole number between ${MIN_EXPORT_TTL_HOURS} and ${MAX_EXPORT_TTL_HOURS}.`, 'export_invalid_args');
  }
  const parsed = Number(value);
  if (!Number.isSafeInteger(parsed) || parsed < MIN_EXPORT_TTL_HOURS || parsed > MAX_EXPORT_TTL_HOURS) {
    throw new ExportPullError(`--ttl-hours must be a whole number between ${MIN_EXPORT_TTL_HOURS} and ${MAX_EXPORT_TTL_HOURS}.`, 'export_invalid_args');
  }
  return parsed;
}

function parseEnvTtl(raw: string): number {
  const trimmed = raw.trim();
  if (/^\d+$/.test(trimmed)) {
    const parsed = Number(trimmed);
    if (Number.isSafeInteger(parsed) && parsed >= MIN_EXPORT_TTL_HOURS && parsed <= MAX_EXPORT_TTL_HOURS) {
      return parsed;
    }
  }
  return DEFAULT_EXPORT_TTL_HOURS;
}

/** Parse CLI arguments; throws ExportPullError with a token-free message on bad input. */
export function parseArguments(argv: string[]): ParsedCliOptions {
  if (argv.length === 0 || argv[0] === '--help' || argv[0] === '-h' || argv[0] === 'help') {
    return {
      command: 'help',
      request: {},
      json: false,
      preflight: false,
      failOnPartial: false
    };
  }

  const parsed: ParsedCliOptions = {
    command: 'help',
    request: {},
    json: false,
    preflight: false,
    failOnPartial: false
  };
  const positionals: string[] = [];
  let commandSet = false;

  for (let i = 0; i < argv.length; ) {
    const arg = argv[i];
    if (arg.startsWith('--')) {
      const eqIndex = arg.indexOf('=');
      const name = eqIndex >= 0 ? arg.slice(0, eqIndex) : arg;
      const inline = eqIndex >= 0 ? arg.slice(eqIndex + 1) : undefined;

      switch (name) {
        case '--posts-in-range':
          if (inline !== undefined) throw new ExportPullError('Option --posts-in-range does not take a value.', 'export_invalid_args');
          parsed.request.includePostsInRange = true;
          i += 1;
          break;
        case '--include-content':
          if (inline !== undefined) throw new ExportPullError('Option --include-content does not take a value.', 'export_invalid_args');
          parsed.request.includeContent = true;
          i += 1;
          break;
        case '--preflight':
          if (inline !== undefined) throw new ExportPullError('Option --preflight does not take a value.', 'export_invalid_args');
          parsed.preflight = true;
          i += 1;
          break;
        case '--fail-on-partial':
          if (inline !== undefined) throw new ExportPullError('Option --fail-on-partial does not take a value.', 'export_invalid_args');
          parsed.failOnPartial = true;
          i += 1;
          break;
        case '--json':
          if (inline !== undefined) throw new ExportPullError('Option --json does not take a value.', 'export_invalid_args');
          parsed.json = true;
          i += 1;
          break;
        case '--preset': {
          const { value, next } = takeValue(argv, i, name, inline);
          if (!(EXPORT_PRESETS as readonly string[]).includes(value)) {
            throw new ExportPullError('Choose a valid preset: minimal, standard, full or custom.', 'export_invalid_args');
          }
          parsed.request.preset = value;
          i = next;
          break;
        }
        case '--parts': {
          const { value, next } = takeValue(argv, i, name, inline);
          const list = splitList(value);
          if (list.length === 0) {
            throw new ExportPullError('--parts requires at least one part name.', 'export_invalid_args');
          }
          parsed.request.parts = list;
          i = next;
          break;
        }
        case '--since': {
          const { value, next } = takeValue(argv, i, name, inline);
          parsed.request.since = value;
          i = next;
          break;
        }
        case '--from': {
          const { value, next } = takeValue(argv, i, name, inline);
          parsed.request.from = value;
          i = next;
          break;
        }
        case '--to': {
          const { value, next } = takeValue(argv, i, name, inline);
          parsed.request.to = value;
          i = next;
          break;
        }
        case '--research-date': {
          const { value, next } = takeValue(argv, i, name, inline);
          parsed.request.researchDate = value;
          i = next;
          break;
        }
        case '--post': {
          const { value, next } = takeValue(argv, i, name, inline);
          const ids = parsePostValue(value);
          parsed.request.postIds = [...(parsed.request.postIds ?? []), ...ids].filter((id, index, all) => all.indexOf(id) === index);
          i = next;
          break;
        }
        case '--post-type': {
          const { value, next } = takeValue(argv, i, name, inline);
          const list = splitList(value);
          if (list.length === 0) {
            throw new ExportPullError('--post-type requires at least one post type.', 'export_invalid_args');
          }
          parsed.request.postTypes = [...(parsed.request.postTypes ?? []), ...list];
          i = next;
          break;
        }
        case '--meta-key': {
          const { value, next } = takeValue(argv, i, name, inline);
          const key = value.trim();
          if (!key) {
            throw new ExportPullError('--meta-key requires a non-empty meta key.', 'export_invalid_args');
          }
          parsed.request.metaKeys = [...(parsed.request.metaKeys ?? []), key];
          i = next;
          break;
        }
        case '--max-mb': {
          const { value, next } = takeValue(argv, i, name, inline);
          parsed.request.maxMb = parsePositiveInt(value, '--max-mb');
          i = next;
          break;
        }
        case '--out-dir': {
          const { value, next } = takeValue(argv, i, name, inline);
          const dir = value.trim();
          if (!dir) {
            throw new ExportPullError('--out-dir requires a directory.', 'export_invalid_args');
          }
          parsed.outDir = dir;
          i = next;
          break;
        }
        case '--ttl-hours': {
          const { value, next } = takeValue(argv, i, name, inline);
          parsed.ttlHours = parseTtlHours(value);
          i = next;
          break;
        }
        case '--local': {
          const { value, next } = takeValue(argv, i, name, inline);
          const dir = value.trim();
          if (!dir) {
            throw new ExportPullError('--local requires a directory.', 'export_invalid_args');
          }
          parsed.local = dir;
          i = next;
          break;
        }
        default:
          // Never echo a following value; a mistyped --token must not leak a token.
          throw new ExportPullError(`Unknown option: ${name}`, 'export_invalid_args');
      }
      continue;
    }

    if (!commandSet) {
      if (arg === 'pull' || arg === 'preflight' || arg === 'delete' || arg === 'cleanup') {
        parsed.command = arg;
        commandSet = true;
      } else if (arg === 'help') {
        parsed.command = 'help';
        commandSet = true;
      } else {
        throw new ExportPullError('Unknown command.', 'export_invalid_args');
      }
    } else {
      positionals.push(arg);
    }
    i += 1;
  }

  if (!commandSet) {
    throw new ExportPullError('Choose a command: pull, preflight, delete or cleanup.', 'export_invalid_args');
  }
  if (parsed.command === 'help') {
    return parsed;
  }

  if (parsed.command === 'delete') {
    if (parsed.local !== undefined || parsed.preflight || parsed.failOnPartial) {
      throw new ExportPullError('delete only accepts an export ID, --out-dir and --json.', 'export_invalid_args');
    }
    if (positionals.length === 0) {
      throw new ExportPullError('delete requires an export ID.', 'export_invalid_args');
    }
    if (positionals.length > 1) {
      throw new ExportPullError('delete accepts exactly one export ID.', 'export_invalid_args');
    }
    parsed.exportId = positionals[0];
    return parsed;
  }

  if (parsed.local !== undefined && parsed.command !== 'cleanup') {
    throw new ExportPullError('--local is only valid for cleanup.', 'export_invalid_args');
  }
  if (parsed.command === 'cleanup') {
    if (positionals.length > 0) {
      throw new ExportPullError('cleanup takes no positional arguments; use --local <dir> for a local copy.', 'export_invalid_args');
    }
    if (parsed.preflight || parsed.failOnPartial) {
      throw new ExportPullError('--preflight and --fail-on-partial are only valid for pull.', 'export_invalid_args');
    }
    return parsed;
  }

  if (positionals.length > 0) {
    throw new ExportPullError('Unexpected extra argument.', 'export_invalid_args');
  }
  if (parsed.command === 'preflight' && (parsed.preflight || parsed.failOnPartial)) {
    throw new ExportPullError('--preflight and --fail-on-partial are only valid for pull.', 'export_invalid_args');
  }
  if (parsed.request.parts && parsed.request.parts.length > 0 && !parsed.request.preset) {
    parsed.request.preset = 'custom';
  }
  return parsed;
}

function formatPullHuman(summary: {
  export_id: string;
  dir: string;
  file: string;
  status: string;
  bytes: number;
  sha256: string;
  counts: Record<string, any>;
  cuts: any[];
  problems: any[];
  expires_at: string;
}): string {
  const lines = [
    `Export ${summary.export_id} saved: ${summary.file}`,
    `Status: ${summary.status || 'unknown'} · ${summary.bytes} bytes · sha256 ${summary.sha256}`,
    `Expires: ${summary.expires_at}`
  ];
  const counts = summary.counts && typeof summary.counts === 'object' ? summary.counts : {};
  const countKeys = Object.keys(counts);
  if (countKeys.length > 0) {
    lines.push(`Counts: ${countKeys.map((key) => `${key}=${counts[key]}`).join(', ')}`);
  }
  lines.push(`Cuts: ${summary.cuts.length} · Problems: ${summary.problems.length}`);
  return lines.join('\n') + '\n';
}

function formatPreflightHuman(summary: Record<string, any>): string {
  const lines = [`Preflight export (${String(summary.preset ?? 'custom')})`];
  if (summary.from_utc || summary.to_utc) {
    lines.push(`Period: ${String(summary.from_utc ?? '')} to ${String(summary.to_utc ?? '')} UTC`);
  }
  const parts = Array.isArray(summary.parts) ? summary.parts.map(String) : [];
  lines.push(`Parts: ${parts.length > 0 ? parts.join(', ') : '(none)'}`);
  const counts = summary.counts && typeof summary.counts === 'object' ? summary.counts : {};
  for (const part of parts) {
    lines.push(`  ${part}: ${counts[part] ?? 0}`);
  }
  const warnings = Array.isArray(summary.warnings) ? summary.warnings : [];
  const problems = Array.isArray(summary.problems) ? summary.problems : [];
  lines.push(`Warnings: ${warnings.length} · Problems: ${problems.length}`);
  return lines.join('\n') + '\n';
}

/**
 * Run the export CLI. Returns the process exit code; never throws.
 * Dependencies are injectable for tests (env, fetch, clock, stdout, stderr).
 */
export async function runExportCli(argv: string[], deps: CliDependencies = {}): Promise<number> {
  const env = deps.env ?? process.env;
  const envString = (key: string): string => String(env[key] ?? '').trim();
  const tokenForRedaction = envString('PRESSHUB_EXPORT_PULL_TOKEN');
  const rawStdout = deps.stdout ?? ((text: string) => {
    process.stdout.write(text);
  });
  const rawStderr = deps.stderr ?? ((text: string) => {
    process.stderr.write(text);
  });
  const stdout = (text: string) => rawStdout(redactSecrets(String(text), tokenForRedaction));
  const stderr = (text: string) => rawStderr(redactSecrets(String(text), tokenForRedaction));
  const nowFn = deps.now ?? (() => new Date());

  try {
    const parsed = parseArguments(argv);
    if (parsed.command === 'help') {
      stdout(USAGE);
      return 0;
    }

    const ttlHours = parsed.ttlHours ?? parseEnvTtl(envString('PRESSHUB_EXPORT_TTL_HOURS'));
    const outDir = path.resolve(parsed.outDir ?? (envString('PRESSHUB_EXPORT_DIR') || DEFAULT_EXPORT_DIR));
    const nowDate = nowFn();
    const ttlMs = ttlHours * 3600 * 1000;

    if (parsed.command === 'delete') {
      const dir = deleteExportDir(outDir, parsed.exportId as string);
      if (parsed.json) {
        stdout(JSON.stringify({ export_id: parsed.exportId, dir, deleted: true }, null, 2) + '\n');
      } else {
        stdout(`Deleted export ${parsed.exportId}: ${dir}\n`);
      }
      return 0;
    }

    if (parsed.command === 'cleanup') {
      const root = parsed.local ? path.resolve(parsed.local) : outDir;
      const result = cleanupExports(root, ttlMs, nowDate);
      if (parsed.json) {
        stdout(JSON.stringify(result, null, 2) + '\n');
      } else {
        stdout(`Cleanup ${result.dir}: removed ${result.removed.length}, kept ${result.kept.length}, skipped ${result.skipped.length}\n`);
        for (const name of result.removed) {
          stdout(`  removed ${name}\n`);
        }
        for (const name of result.skipped) {
          stdout(`  skipped ${name}\n`);
        }
      }
      return 0;
    }

    const body = buildRequestPayload(parsed.request, nowDate);
    const wpUrl = envString('PRESSHUB_WP_URL');
    const token = tokenForRedaction;
    if (!wpUrl) {
      throw new ExportPullError('PRESSHUB_WP_URL is not set in the environment or .env file.', 'export_config');
    }
    if (!token) {
      throw new ExportPullError('PRESSHUB_EXPORT_PULL_TOKEN is not set in the environment or .env file.', 'export_config');
    }
    const client = new ExportPullClient({ wpUrl, token, fetchFn: deps.fetchFn });

    // Every pull and preflight sweeps expired exports first.
    cleanupExports(outDir, ttlMs, nowDate);

    if (parsed.command === 'preflight') {
      const summary = scrubSecretsDeep(await client.preflight(body), token);
      if (parsed.json) {
        stdout(JSON.stringify(summary, null, 2) + '\n');
      } else {
        stdout(formatPreflightHuman(summary));
      }
      return 0;
    }

    let preflightSummary: Record<string, any> | null = null;
    if (parsed.preflight) {
      preflightSummary = scrubSecretsDeep(await client.preflight(body), token);
    }
    const baseExistedBeforePull = fs.existsSync(outDir);
    let createdDir: string | null = null;
    try {
      const { exportId, response } = await client.pull(body);
      const dir = createExportDir(outDir, exportId);
      createdDir = dir;
      const exportFile = path.join(dir, 'export.json');
      const streamed = await streamResponseToFile(response, exportFile);
      let parsedExport: any;
      try {
        parsedExport = JSON.parse(fs.readFileSync(exportFile, 'utf8'));
      } catch {
        throw new ExportPullError('The export response was not valid JSON.', 'export_invalid_json');
      }
      if (!parsedExport || typeof parsedExport !== 'object' || Array.isArray(parsedExport)) {
        throw new ExportPullError('The export response was not a JSON object.', 'export_invalid_json');
      }
      const status = typeof parsedExport.status === 'string' ? parsedExport.status : '';
      const manifest = parsedExport.manifest && typeof parsedExport.manifest === 'object' ? parsedExport.manifest : {};
      const counts = manifest.counts && typeof manifest.counts === 'object' && !Array.isArray(manifest.counts)
        ? manifest.counts
        : (parsedExport.counts && typeof parsedExport.counts === 'object' && !Array.isArray(parsedExport.counts) ? parsedExport.counts : {});
      const cuts = Array.isArray(parsedExport.cuts) ? parsedExport.cuts : [];
      const problems = Array.isArray(parsedExport.problems) ? parsedExport.problems : [];
      const expiresAt = new Date(nowDate.getTime() + ttlMs).toISOString();
      const summary = scrubSecretsDeep({
        export_id: exportId,
        dir,
        file: exportFile,
        status,
        bytes: streamed.bytes,
        sha256: streamed.sha256,
        counts,
        cuts,
        problems,
        expires_at: expiresAt
      }, token);
      writeJsonPrivate(path.join(dir, 'pull.json'), scrubSecretsDeep({
        export_id: exportId,
        request: body,
        created_at: nowDate.toISOString(),
        finished_at: nowFn().toISOString(),
        http_status: 200,
        bytes: streamed.bytes,
        sha256: streamed.sha256,
        status,
        counts,
        cuts,
        problems,
        ttl_hours: ttlHours,
        expires_at: expiresAt
      }, token));
      if (preflightSummary) {
        writeJsonPrivate(path.join(dir, 'preflight.json'), preflightSummary);
      }
      if (parsed.json) {
        stdout(JSON.stringify(summary, null, 2) + '\n');
      } else {
        stdout(formatPullHuman(summary));
      }
      if (parsed.failOnPartial && status !== 'complete') {
        return 1;
      }
      return 0;
    } catch (err) {
      if (createdDir) {
        try {
          fs.rmSync(createdDir, { recursive: true, force: true });
        } catch {
          // best effort remove of the partial export folder
        }
      }
      if (!baseExistedBeforePull) {
        try {
          if (fs.existsSync(outDir) && fs.readdirSync(outDir).length === 0) {
            fs.rmdirSync(outDir);
          }
        } catch {
          // best effort remove of a newly-created empty base folder
        }
      }
      throw err;
    }
  } catch (err: any) {
    const message = err && err.message ? String(err.message) : String(err);
    stderr(`Error: ${redactSecrets(message, tokenForRedaction)}\n`);
    return 1;
  }
}

if (require.main === module) {
  loadEnv();
  runExportCli(process.argv.slice(2))
    .then((code) => {
      process.exitCode = code;
    })
    .catch((err: any) => {
      process.stderr.write(`Error: ${err && err.message ? err.message : String(err)}\n`);
      process.exitCode = 1;
    });
}
