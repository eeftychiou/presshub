import path from 'path';
import { loadEnv } from '../config';
import {
  ExportCliError,
  ExportPullClient,
  PullResult,
  buildRequestBody,
  cleanupDirectory,
  deleteExport,
  redactToken,
  DEFAULT_EXPORT_DIR,
  DEFAULT_EXPORT_TTL_HOURS,
  MIN_EXPORT_TTL_HOURS,
  MAX_EXPORT_TTL_HOURS,
  VALID_PRESETS
} from '../export/client';

export interface CliIo {
  env?: NodeJS.ProcessEnv;
  now?: Date;
  stdout?: (text: string) => void;
  stderr?: (text: string) => void;
}

interface ParsedArgs {
  command: string;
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
  outDir?: string;
  ttlHours?: number;
  preflight?: boolean;
  json?: boolean;
  failOnPartial?: boolean;
  localDir?: string;
  exportId?: string;
}

export const EXPORT_USAGE = `Usage: npm run export -- <command> [options]

Commands:
  pull      Pull an export from WordPress into a private folder
  preflight Read-only dry run (counts, warnings, limits)
  delete ID Delete one export folder
  cleanup   Delete expired export folders (or cleanup --local <dir> for local copies)

Shared options:
  --preset minimal|standard|full|custom
  --parts p1,p2                  Part IDs (with custom preset)
  --since 30m|12h|24h|7d         Period from now - span to now (UTC)
  --from YYYY-MM-DDTHH:MM:SSZ    Period start (UTC)
  --to YYYY-MM-DDTHH:MM:SSZ      Period end (UTC)
  --research-date YYYY-MM-DD     Whole research day
  --post ID[,ID]                 Post IDs (repeatable)
  --posts-in-range               Include posts in the period
  --post-type TYPE               Public post types (repeatable)
  --meta-key KEY                 Extra post meta keys (repeatable)
  --include-content              Include prompt/response text
  --max-mb N                     Per-request size cap
  --out-dir DIR                  Export directory (default PRESSHUB_EXPORT_DIR)
  --ttl-hours N                  Retention hours, 1-168 (default 24)
  --preflight                    With pull: run preflight first and save preflight.json
  --fail-on-partial              Exit non-zero when the export status is partial
  --local DIR                    Cleanup a local exports folder without a token
  --json                         Print JSON output

The export token is read only from PRESSHUB_EXPORT_PULL_TOKEN in the worker .env file.
There is no --token flag.
`;

const VALUE_FLAGS = new Set([
  '--preset', '--parts', '--since', '--from', '--to', '--research-date',
  '--post', '--post-type', '--meta-key', '--max-mb', '--out-dir', '--ttl-hours', '--local'
]);
const BOOLEAN_FLAGS = new Set(['--json', '--preflight', '--include-content', '--posts-in-range', '--fail-on-partial']);

function isHelpArg(arg: string): boolean {
  return arg === '--help' || arg === '-h' || arg === 'help';
}

function parseBoolean(value: string | undefined, name: string): boolean {
  if (value === undefined) return true;
  const lower = value.toLowerCase();
  if (lower === 'true' || lower === '1' || lower === 'yes') return true;
  if (lower === 'false' || lower === '0' || lower === 'no') return false;
  throw new ExportCliError(`Invalid boolean value for ${name}.`);
}

function isValidUtcTimestamp(value: string): boolean {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(value)) {
    return false;
  }
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) {
    return false;
  }
  return parsed.toISOString().replace(/\.\d{3}Z$/, 'Z') === value;
}

function isValidDate(value: string): boolean {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    return false;
  }
  const year = parseInt(value.slice(0, 4), 10);
  const month = parseInt(value.slice(5, 7), 10);
  const day = parseInt(value.slice(8, 10), 10);
  const date = new Date(Date.UTC(year, month - 1, day));
  return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
}

export function parseCliArgs(argv: string[]): ParsedArgs {
  if (argv.length === 0) {
    throw new ExportCliError('Missing command. Run with --help for usage.');
  }
  if (argv.some(isHelpArg)) {
    return { command: 'help' };
  }
  const command = argv[0];
  if (!['pull', 'preflight', 'delete', 'cleanup'].includes(command)) {
    throw new ExportCliError('Unknown command. Use pull, preflight, delete or cleanup.');
  }
  const parsed: ParsedArgs = { command };
  const positional: string[] = [];
  const rest = argv.slice(1);
  let i = 0;
  while (i < rest.length) {
    const raw = rest[i];
    if (!raw.startsWith('-')) {
      positional.push(raw);
      i++;
      continue;
    }
    let name = raw;
    let inlineValue: string | undefined;
    const eq = raw.indexOf('=');
    if (eq !== -1) {
      name = raw.slice(0, eq);
      inlineValue = raw.slice(eq + 1);
    }
    if (name === '--token') {
      throw new ExportCliError('The --token flag is not supported. Put PRESSHUB_EXPORT_PULL_TOKEN in the worker .env file.');
    }
    if (!VALUE_FLAGS.has(name) && !BOOLEAN_FLAGS.has(name)) {
      throw new ExportCliError(`Unknown option: ${name}`);
    }
    if (BOOLEAN_FLAGS.has(name)) {
      const value = parseBoolean(inlineValue, name);
      if (name === '--json') parsed.json = value;
      else if (name === '--preflight') parsed.preflight = value;
      else if (name === '--include-content') parsed.includeContent = value;
      else if (name === '--posts-in-range') parsed.includePostsInRange = value;
      else if (name === '--fail-on-partial') parsed.failOnPartial = value;
      i++;
      continue;
    }
    let value = inlineValue;
    if (value === undefined) {
      const next = rest[i + 1];
      if (next === undefined || next.startsWith('--')) {
        throw new ExportCliError(`Missing value for ${name}.`);
      }
      value = next;
      i += 2;
    } else {
      i++;
    }
    switch (name) {
      case '--preset':
        if (!(VALID_PRESETS as readonly string[]).includes(value)) {
          throw new ExportCliError('Invalid --preset value. Use minimal, standard, full or custom.');
        }
        parsed.preset = value;
        break;
      case '--parts': {
        const values = value.split(',').map((v) => v.trim()).filter((v) => v !== '');
        if (values.length === 0) throw new ExportCliError('--parts needs at least one part ID.');
        parsed.parts = [...(parsed.parts || []), ...values];
        break;
      }
      case '--since':
        if (parsed.since !== undefined) throw new ExportCliError('Use --since only once.');
        parsed.since = value;
        break;
      case '--from':
        if (!isValidUtcTimestamp(value)) throw new ExportCliError('Invalid --from value. Use UTC YYYY-MM-DDTHH:MM:SSZ.');
        parsed.from = value;
        break;
      case '--to':
        if (!isValidUtcTimestamp(value)) throw new ExportCliError('Invalid --to value. Use UTC YYYY-MM-DDTHH:MM:SSZ.');
        parsed.to = value;
        break;
      case '--research-date':
        if (!isValidDate(value)) throw new ExportCliError('Invalid --research-date value. Use YYYY-MM-DD.');
        parsed.researchDate = value;
        break;
      case '--post': {
        const values = value.split(',').map((v) => v.trim()).filter((v) => v !== '');
        if (values.length === 0) throw new ExportCliError('--post needs at least one numeric post ID.');
        const ids: number[] = [];
        for (const item of values) {
          if (!/^\d+$/.test(item) || parseInt(item, 10) <= 0) {
            throw new ExportCliError('Invalid --post value. Use positive numeric post IDs.');
          }
          ids.push(parseInt(item, 10));
        }
        parsed.postIds = [...(parsed.postIds || []), ...ids];
        break;
      }
      case '--post-type': {
        const values = value.split(',').map((v) => v.trim()).filter((v) => v !== '');
        if (values.length === 0) throw new ExportCliError('--post-type needs a post type.');
        parsed.postTypes = [...(parsed.postTypes || []), ...values];
        break;
      }
      case '--meta-key':
        if (value.trim() === '') throw new ExportCliError('--meta-key needs a meta key.');
        parsed.metaKeys = [...(parsed.metaKeys || []), value.trim()];
        break;
      case '--max-mb': {
        if (!/^\d+$/.test(value) || parseInt(value, 10) <= 0) {
          throw new ExportCliError('Invalid --max-mb value. Use a positive whole number of MB.');
        }
        parsed.maxMb = parseInt(value, 10);
        break;
      }
      case '--out-dir':
        if (value.trim() === '') throw new ExportCliError('--out-dir needs a folder.');
        parsed.outDir = value;
        break;
      case '--ttl-hours': {
        if (!/^\d+$/.test(value)) {
          throw new ExportCliError(`Invalid --ttl-hours value. Use ${MIN_EXPORT_TTL_HOURS}-${MAX_EXPORT_TTL_HOURS} hours.`);
        }
        const ttl = parseInt(value, 10);
        if (ttl < MIN_EXPORT_TTL_HOURS || ttl > MAX_EXPORT_TTL_HOURS) {
          throw new ExportCliError(`Invalid --ttl-hours value. Use ${MIN_EXPORT_TTL_HOURS}-${MAX_EXPORT_TTL_HOURS} hours.`);
        }
        parsed.ttlHours = ttl;
        break;
      }
      case '--local':
        if (command !== 'cleanup') {
          throw new ExportCliError('--local is only valid with cleanup.');
        }
        if (value.trim() === '') throw new ExportCliError('--local needs a folder.');
        parsed.localDir = value;
        break;
      default:
        throw new ExportCliError(`Unknown option: ${name}`);
    }
  }
  if (command === 'delete') {
    if (positional.length !== 1) {
      throw new ExportCliError('delete needs exactly one export ID.');
    }
    parsed.exportId = positional[0];
  } else if (positional.length > 0) {
    throw new ExportCliError('Unexpected argument.');
  }
  if (parsed.parts && parsed.parts.length > 0 && !parsed.preset) {
    parsed.preset = 'custom';
  }
  if (parsed.failOnPartial && command !== 'pull') {
    throw new ExportCliError('--fail-on-partial is only valid with pull.');
  }
  if (parsed.preflight && command !== 'pull' && command !== 'preflight') {
    throw new ExportCliError('--preflight is only valid with pull or preflight.');
  }
  return parsed;
}

function envTtlHours(env: NodeJS.ProcessEnv): number {
  const raw = String(env.PRESSHUB_EXPORT_TTL_HOURS ?? '').trim();
  if (!raw) return DEFAULT_EXPORT_TTL_HOURS;
  if (!/^\d+$/.test(raw)) return DEFAULT_EXPORT_TTL_HOURS;
  const ttl = parseInt(raw, 10);
  if (ttl < MIN_EXPORT_TTL_HOURS) return MIN_EXPORT_TTL_HOURS;
  if (ttl > MAX_EXPORT_TTL_HOURS) return MAX_EXPORT_TTL_HOURS;
  return ttl;
}

function requireToken(env: NodeJS.ProcessEnv): string {
  const token = String(env.PRESSHUB_EXPORT_PULL_TOKEN ?? '').trim();
  if (!token) {
    throw new ExportCliError('PRESSHUB_EXPORT_PULL_TOKEN is not set. Add the export pull token to the worker .env file (not PRESSHUB_WORKER_SECRET).');
  }
  return token;
}

function formatPullHuman(result: PullResult): string {
  const lines = [
    `Export ID: ${result.export_id}`,
    `File: ${result.file}`,
    `Status: ${result.status}`,
    `Bytes: ${result.bytes}`,
    `SHA-256: ${result.sha256}`,
    `Expires: ${result.expires_at}`,
    `Counts: ${JSON.stringify(result.counts)}`,
    `Cuts: ${result.cuts.length}`,
    `Problems: ${result.problems.length}`
  ];
  if (result.status !== 'complete') {
    lines.push('Warning: export is partial; see export.json cuts/problems.');
  }
  return lines.join('\n') + '\n';
}

function formatPreflightHuman(summary: any): string {
  return [
    `Export ID: ${summary?.export_id ?? ''}`,
    `Preset: ${summary?.preset ?? ''}`,
    `Parts: ${Array.isArray(summary?.parts) ? summary.parts.join(', ') : ''}`,
    `Counts: ${JSON.stringify(summary?.counts ?? {})}`,
    `Problems: ${JSON.stringify(summary?.problems ?? [])}`,
    `Warnings: ${JSON.stringify(summary?.warnings ?? [])}`,
    `Limits: ${JSON.stringify(summary?.limits ?? {})}`
  ].join('\n') + '\n';
}

export async function runCli(argv: string[], io: CliIo = {}): Promise<number> {
  const env = io.env !== undefined ? io.env : (() => {
    loadEnv();
    return process.env;
  })();
  const now = io.now || new Date();
  const tokenForRedaction = String(env.PRESSHUB_EXPORT_PULL_TOKEN ?? '').trim();
  const writeOut = (text: string) => (io.stdout ? io.stdout(text) : process.stdout.write(text));
  const writeErr = (text: string) => (io.stderr ? io.stderr(text) : process.stderr.write(text));
  const out = (text: string) => writeOut(redactToken(text, tokenForRedaction));
  const err = (text: string) => writeErr(redactToken(text, tokenForRedaction));

  try {
    const parsed = parseCliArgs(argv);
    if (parsed.command === 'help') {
      out(EXPORT_USAGE);
      return 0;
    }
    const outDir = path.resolve(String(parsed.outDir || env.PRESSHUB_EXPORT_DIR || DEFAULT_EXPORT_DIR));
    const ttlHours = parsed.ttlHours !== undefined ? parsed.ttlHours : envTtlHours(env);

    if (parsed.command === 'pull' || parsed.command === 'preflight') {
      const token = requireToken(env);
      const wpUrl = String(env.PRESSHUB_WP_URL ?? '').trim();
      const client = new ExportPullClient({ wpUrl, token });
      const body = buildRequestBody(
        {
          preset: parsed.preset,
          parts: parsed.parts,
          from: parsed.from,
          to: parsed.to,
          since: parsed.since,
          researchDate: parsed.researchDate,
          postIds: parsed.postIds,
          includePostsInRange: parsed.includePostsInRange,
          postTypes: parsed.postTypes,
          metaKeys: parsed.metaKeys,
          includeContent: parsed.includeContent,
          maxMb: parsed.maxMb
        },
        now
      );
      try {
        cleanupDirectory(outDir, ttlHours, now);
      } catch {
        // A sweep failure must not stop the requested export/preflight.
      }
      if (parsed.command === 'preflight') {
        const summary = await client.preflight(body);
        if (parsed.json) out(JSON.stringify(summary) + '\n');
        else out(formatPreflightHuman(summary));
        return 0;
      }
      let preflightSummary: unknown;
      if (parsed.preflight) {
        preflightSummary = await client.preflight(body);
      }
      const result = await client.pull(body, {
        baseDir: outDir,
        ttlHours,
        now,
        preflightSummary
      });
      if (parsed.json) out(JSON.stringify(result) + '\n');
      else out(formatPullHuman(result));
      if (parsed.failOnPartial && result.status !== 'complete') {
        return 1;
      }
      return 0;
    }

    if (parsed.command === 'delete') {
      const result = deleteExport(outDir, parsed.exportId as string);
      if (parsed.json) out(JSON.stringify({ command: 'delete', ...result }) + '\n');
      else out(`Deleted export ${result.export_id} at ${result.dir}\n`);
      return 0;
    }

    if (parsed.command === 'cleanup') {
      const targetDir = parsed.localDir !== undefined ? path.resolve(parsed.localDir) : outDir;
      const result = cleanupDirectory(targetDir, ttlHours, now);
      const summary = { command: 'cleanup', ...result, count: result.removed.length };
      if (parsed.json) out(JSON.stringify(summary) + '\n');
      else out(`Cleaned ${result.dir}: removed ${result.removed.length}, kept ${result.kept.length}, skipped ${result.skipped.length}\n`);
      return 0;
    }
    throw new ExportCliError('Unknown command.');
  } catch (caught) {
    const message = caught instanceof Error ? caught.message : String(caught);
    err(`Error: ${message}\n`);
    return 1;
  }
}

if (require.main === module) {
  runCli(process.argv.slice(2))
    .then((code) => {
      process.exitCode = code;
    })
    .catch((caught) => {
      process.stderr.write(`Error: ${caught?.message || String(caught)}\n`);
      process.exitCode = 1;
    });
}
