import crypto from 'crypto';
import fs from 'fs';
import path from 'path';

/** Error raised by the export pull CLI and client; message never contains the token. */
export class ExportPullError extends Error {
  public readonly code: string;
  public readonly status?: number;

  constructor(message: string, code = 'export_error', status?: number) {
    super(message);
    this.name = 'ExportPullError';
    this.code = code;
    this.status = status;
  }
}

/** WordPress generates export IDs with this shape; the CLI validates them on receipt. */
export const EXPORT_ID_PATTERN = /^[a-z0-9-]+$/;
export const MAX_EXPORT_ID_LENGTH = 128;

export function validateExportId(exportId: string): string {
  if (typeof exportId !== 'string' || exportId.length === 0 || exportId.length > MAX_EXPORT_ID_LENGTH || !EXPORT_ID_PATTERN.test(exportId)) {
    throw new ExportPullError('Invalid export ID.', 'export_invalid_id');
  }
  return exportId;
}

export function isInsideDirectory(rootDir: string, target: string): boolean {
  const root = path.resolve(rootDir);
  const resolved = path.resolve(target);
  if (resolved === root) {
    return false;
  }
  const prefix = root.endsWith(path.sep) ? root : root + path.sep;
  return resolved.startsWith(prefix);
}

/** Resolve one export folder inside rootDir, refusing traversal or invalid IDs. */
export function resolveExportDir(rootDir: string, exportId: string): string {
  validateExportId(exportId);
  const root = path.resolve(rootDir);
  const dir = path.resolve(root, exportId);
  if (path.dirname(dir) !== root || !isInsideDirectory(root, dir)) {
    throw new ExportPullError('Export path escapes the export directory.', 'export_invalid_id');
  }
  return dir;
}

export function ensureDirectoryPrivate(dir: string): void {
  fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
}

/** Create a new 0700 export folder; refuses to overwrite an existing one. */
export function createExportDir(rootDir: string, exportId: string): string {
  const root = path.resolve(rootDir);
  const dir = resolveExportDir(root, exportId);
  ensureDirectoryPrivate(root);
  try {
    fs.mkdirSync(dir, { mode: 0o700 });
  } catch (err: any) {
    if (err && err.code === 'EEXIST') {
      throw new ExportPullError(`Export folder already exists: ${exportId}`, 'export_exists');
    }
    throw new ExportPullError(`Could not create export folder: ${err && err.message ? err.message : err}`, 'export_write_failed');
  }
  try {
    fs.chmodSync(dir, 0o700);
  } catch {
    // Best effort on filesystems without POSIX modes.
  }
  return dir;
}

/** Write a JSON metadata file with mode 0600. */
export function writeJsonPrivate(filePath: string, value: unknown): void {
  const data = JSON.stringify(value, null, 2) + '\n';
  try {
    fs.writeFileSync(filePath, data, { encoding: 'utf8', mode: 0o600, flag: 'wx' });
    try {
      fs.chmodSync(filePath, 0o600);
    } catch {
      // Best effort on filesystems without POSIX modes.
    }
  } catch (err: any) {
    throw new ExportPullError(`Could not write ${path.basename(filePath)}: ${err && err.message ? err.message : err}`, 'export_write_failed');
  }
}

/** Stream a fetch response body to disk, creating the file with mode 0600. */
export async function streamResponseToFile(response: { body: any }, filePath: string): Promise<{ bytes: number; sha256: string }> {
  const body = response && response.body;
  if (!body || typeof body.getReader !== 'function') {
    throw new ExportPullError('The export response had no body.', 'export_empty_body');
  }
  let fd: number;
  try {
    fd = fs.openSync(filePath, 'wx', 0o600);
  } catch (err: any) {
    throw new ExportPullError(`Could not create export.json: ${err && err.message ? err.message : err}`, 'export_write_failed');
  }
  try {
    fs.chmodSync(filePath, 0o600);
  } catch {
    // Best effort on filesystems without POSIX modes.
  }
  const hash = crypto.createHash('sha256');
  let bytes = 0;
  const writeChunk = (value: any): void => {
    if (!value || !value.byteLength) {
      return;
    }
    const chunk = Buffer.from(value.buffer, value.byteOffset, value.byteLength);
    let offset = 0;
    while (offset < chunk.length) {
      offset += fs.writeSync(fd, chunk, offset, chunk.length - offset);
    }
    hash.update(chunk);
    bytes += chunk.length;
  };
  try {
    if (typeof body.getReader === 'function') {
      const reader = body.getReader();
      try {
        while (true) {
          const { done, value } = await reader.read();
          if (done) {
            break;
          }
          writeChunk(value);
        }
      } catch (err: any) {
        try {
          if (typeof reader.cancel === 'function') {
            await reader.cancel();
          }
        } catch {
          // ignore cancel errors
        }
        throw err;
      }
    } else if (typeof body[Symbol.asyncIterator] === 'function') {
      for await (const value of body) {
        writeChunk(value);
      }
    } else {
      throw new Error('unsupported response body stream');
    }
  } catch (err: any) {
    try {
      fs.closeSync(fd);
    } catch {
      // ignore close errors
    }
    throw new ExportPullError(`Export download failed: ${err && err.message ? err.message : err}`, 'export_stream_failed');
  }
  try {
    fs.closeSync(fd);
  } catch {
    // ignore close errors
  }
  return { bytes, sha256: hash.digest('hex') };
}

/** Read pull.json if present and valid. */
export function readPullMeta(dir: string): Record<string, any> | null {
  try {
    const raw = fs.readFileSync(path.join(dir, 'pull.json'), 'utf8');
    const parsed = JSON.parse(raw);
    return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : null;
  } catch {
    return null;
  }
}

/** A folder is expired when pull.json expires_at has passed, or (without it) its mtime is older than the TTL. */
export function isExportExpired(dir: string, ttlMs: number, now: Date): boolean {
  const meta = readPullMeta(dir);
  if (meta && typeof meta.expires_at === 'string') {
    const expires = Date.parse(meta.expires_at);
    if (Number.isFinite(expires)) {
      return expires <= now.getTime();
    }
  }
  try {
    const stat = fs.statSync(dir);
    return now.getTime() - stat.mtimeMs > ttlMs;
  } catch {
    return false;
  }
}

export interface CleanupResult {
  dir: string;
  removed: string[];
  kept: string[];
  skipped: string[];
}

/**
 * Sweep expired export directories under rootDir, checking containment and skipping
 * files and symlinks. Never touches anything outside rootDir.
 */
export function cleanupExports(rootDir: string, ttlMs: number, now: Date): CleanupResult {
  const root = path.resolve(rootDir);
  const result: CleanupResult = { dir: root, removed: [], kept: [], skipped: [] };
  if (!fs.existsSync(root)) {
    return result;
  }
  let entries: fs.Dirent[];
  try {
    entries = fs.readdirSync(root, { withFileTypes: true });
  } catch (err: any) {
    throw new ExportPullError(`Could not read export folder: ${err && err.message ? err.message : err}`, 'export_cleanup_failed');
  }
  entries.sort((a, b) => a.name.localeCompare(b.name));
  for (const entry of entries) {
    if (entry.name.length === 0 || entry.name.length > MAX_EXPORT_ID_LENGTH || !EXPORT_ID_PATTERN.test(entry.name)) {
      result.skipped.push(entry.name);
      continue;
    }
    const candidate = path.resolve(root, entry.name);
    if (path.dirname(candidate) !== root || !isInsideDirectory(root, candidate)) {
      result.skipped.push(entry.name);
      continue;
    }
    let stat: fs.Stats;
    try {
      stat = fs.lstatSync(candidate);
    } catch {
      result.skipped.push(entry.name);
      continue;
    }
    if (stat.isSymbolicLink() || !stat.isDirectory()) {
      result.skipped.push(entry.name);
      continue;
    }
    try {
      if (isExportExpired(candidate, ttlMs, now)) {
        fs.rmSync(candidate, { recursive: true, force: true });
        result.removed.push(entry.name);
      } else {
        result.kept.push(entry.name);
      }
    } catch (err: any) {
      throw new ExportPullError(`Could not clean ${entry.name}: ${err && err.message ? err.message : err}`, 'export_cleanup_failed');
    }
  }
  return result;
}

/** Delete one export folder by ID; refuses invalid IDs, symlinks and paths outside rootDir. */
export function deleteExportDir(rootDir: string, exportId: string): string {
  const dir = resolveExportDir(rootDir, exportId);
  if (!fs.existsSync(dir)) {
    throw new ExportPullError(`Export not found: ${exportId}`, 'export_not_found');
  }
  let stat: fs.Stats;
  try {
    stat = fs.lstatSync(dir);
  } catch (err: any) {
    throw new ExportPullError(`Could not inspect export folder: ${err && err.message ? err.message : err}`, 'export_delete_failed');
  }
  if (stat.isSymbolicLink() || !stat.isDirectory()) {
    throw new ExportPullError(`Refusing to delete a non-directory export path: ${exportId}`, 'export_not_directory');
  }
  try {
    fs.rmSync(dir, { recursive: true, force: true });
  } catch (err: any) {
    throw new ExportPullError(`Could not delete export folder: ${err && err.message ? err.message : err}`, 'export_delete_failed');
  }
  return dir;
}
