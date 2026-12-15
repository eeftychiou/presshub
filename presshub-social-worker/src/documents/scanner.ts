import crypto from 'crypto';
import fs from 'fs';
import os from 'os';
import path from 'path';
import { Page } from 'playwright';
import { connectOrLaunchChrome, ChromeConnection } from '../automation/browser-helper';
import { getReaderSessionsDir } from '../automation/session-manager';
import { WorkerLogger } from '../logger';

export interface DocumentPortalTarget {
  source_id?: string;
  source_name: string;
  portal_url: string;
  seed?: boolean;
}

export interface RawDocumentLink {
  url: string;
  text: string;
}

export interface DownloadedDocumentItem {
  url: string;
  title: string;
  source_name: string;
  portal_url: string;
  mime: string;
  filename: string;
  content_b64: string;
}

export interface SeededPortalResult {
  portal_url: string;
  urls: string[];
}

export interface ScanDocumentResult {
  items: DownloadedDocumentItem[];
  seededPortals: SeededPortalResult[];
  skippedUrls: string[];
}

export interface ScanDocumentOptions {
  headless?: boolean;
  userDataDir?: string;
  archiveDir?: string;
  retentionDays?: number;
  maxDocsPerTarget?: number;
  onItem?: (item: DownloadedDocumentItem) => Promise<void>;
  onSeed?: (seed: SeededPortalResult) => Promise<void>;
}

const DOC_EXT_RE = /\.(pdf|docx)(\?|#|$)/i;

/**
 * Pure helper to filter, normalize, and deduplicate document links.
 * When multiple anchors point to the same URL (e.g. a Parliament committee
 * row with committee name + session date), their distinct labels are joined.
 */
export function dedupeDocumentLinks(rawLinks: RawDocumentLink[]): Array<{ url: string; title: string }> {
  const byUrl = new Map<string, string[]>();

  for (const item of rawLinks) {
    const url = (item.url || '').trim();
    if (!url || !/^https?:\/\//i.test(url) || !DOC_EXT_RE.test(url)) {
      continue;
    }
    const text = (item.text || '').replace(/\s+/g, ' ').trim();
    const existing = byUrl.get(url) || [];
    if (text && !existing.includes(text)) {
      existing.push(text);
    }
    byUrl.set(url, existing);
  }

  const out: Array<{ url: string; title: string }> = [];
  for (const [url, parts] of byUrl.entries()) {
    const title = parts.length > 0
      ? parts.join(' — ').slice(0, 240)
      : path.basename(new URL(url).pathname) || url;
    out.push({ url, title });
  }
  return out;
}

export async function extractDocumentLinksFromPage(page: Page, baseUrl: string): Promise<Array<{ url: string; title: string }>> {
  const rawLinks = await page.evaluate((fallbackBase: string) => {
    const doc = (globalThis as any).document;
    if (!doc) return [];
    const container =
      doc.querySelector('main, [role="main"], article, .main-content, #main-content, .content, #content') ||
      doc.body;
    if (!container) return [];

    const anchors = Array.from(container.querySelectorAll('a[href]')) as any[];
    const results: Array<{ url: string; text: string }> = [];
    for (const a of anchors) {
      if (a.closest('header, nav, footer, [role="navigation"]')) {
        continue;
      }
      const href = a.getAttribute('href') || '';
      if (!href) continue;
      let resolved = '';
      try {
        resolved = new URL(href, doc.baseURI || fallbackBase).toString();
      } catch {
        continue;
      }
      const text = (a.innerText || a.textContent || a.getAttribute('title') || '').replace(/\s+/g, ' ').trim();
      results.push({ url: resolved, text });
    }
    return results;
  }, baseUrl);

  return dedupeDocumentLinks(rawLinks);
}

/**
 * Verify magic bytes (%PDF or PK zip header for DOCX) so HTML 200 error or
 * challenge pages are skipped instead of being uploaded to Gemini.
 */
export function detectDocumentMagic(
  buf: Buffer,
  url: string,
  contentTypeHeader?: string
): { mime: string; filename: string } | null {
  let filename = 'document';
  try {
    const pathname = new URL(url).pathname;
    const base = path.basename(pathname);
    if (base) filename = decodeURIComponent(base);
  } catch {
    // keep default
  }

  if (buf.length >= 4 && buf.subarray(0, 4).toString('ascii') === '%PDF') {
    return {
      mime: 'application/pdf',
      filename: filename.toLowerCase().endsWith('.pdf') ? filename : `${filename}.pdf`
    };
  }

  const ct = (contentTypeHeader || '').toLowerCase();
  const isZipMagic = buf.length >= 2 && buf[0] === 0x50 && buf[1] === 0x4b;
  if (isZipMagic && (ct.includes('wordprocessingml') || ct.includes('zip') || /\.docx(\?|$)/i.test(url))) {
    return {
      mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
      filename: filename.toLowerCase().endsWith('.docx') ? filename : `${filename}.docx`
    };
  }

  return null;
}

/**
 * Treat 0-byte bodies and HTML responses (e.g. Cloudflare 200 challenge pages)
 * as temporary failures so the next scan retries instead of permanently skipping.
 */
export function isTemporaryDownloadFailure(buf: Buffer, contentTypeHeader?: string): boolean {
  if (!buf.length) return true;
  const ct = (contentTypeHeader || '').toLowerCase();
  if (ct.includes('text/html')) return true;
  const head = buf.subarray(0, 64).toString('utf8').trimStart();
  return head.startsWith('<');
}

const WORKER_ROOT_DIR = path.resolve(__dirname, '..', '..');
const DATE_FOLDER_RE = /^\d{4}-\d{2}-\d{2}$/;
const ARCHIVED_FILE_RE = /^[a-z0-9-]+-[0-9a-f]{8}-.+\.(pdf|docx)$/i;

export function resolveDocumentsArchiveDir(archiveDir?: string): string {
  const base =
    archiveDir ||
    (process.env.PRESSHUB_DOCUMENTS_DIR ? process.env.PRESSHUB_DOCUMENTS_DIR.trim() : '') ||
    path.join(WORKER_ROOT_DIR, 'downloads', 'documents');
  if (!fs.existsSync(base)) {
    fs.mkdirSync(base, { recursive: true });
  }
  return base;
}

export function resolveRetentionDays(retentionDays?: number): number {
  if (typeof retentionDays === 'number' && retentionDays > 0) {
    return retentionDays;
  }
  return Math.max(1, Number(process.env.PRESSHUB_DOCUMENTS_RETENTION_DAYS || 180) || 180);
}

/**
 * Persist a verified downloaded document to disk for record-keeping.
 * Organized by date (YYYY-MM-DD) with a short URL hash to prevent collisions.
 */
export function saveDocumentToDisk(
  buf: Buffer,
  url: string,
  detectedFilename: string,
  sourceName: string,
  options: { archiveDir?: string; now?: Date } = {}
): string {
  const baseDir = resolveDocumentsArchiveDir(options.archiveDir);
  const dateFolder = (options.now || new Date()).toISOString().slice(0, 10);
  const dayDir = path.join(baseDir, dateFolder);
  if (!fs.existsSync(dayDir)) {
    fs.mkdirSync(dayDir, { recursive: true });
  }

  const safeSource = (sourceName || 'portal')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 32) || 'portal';
  const urlHash = crypto.createHash('sha256').update(url).digest('hex').slice(0, 8);
  const ext = path.extname(detectedFilename) || '.pdf';
  const stem = path
    .basename(detectedFilename, ext)
    .replace(/[^\p{L}\p{N}._-]+/gu, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 80) || 'document';

  const filePath = path.join(dayDir, `${safeSource}-${urlHash}-${stem}${ext}`);
  fs.writeFileSync(filePath, buf);
  return filePath;
}

/**
 * Remove archived documents older than retentionDays (default 180 days / ~6 months)
 * and clean up any empty date directories. Strictly restricted to YYYY-MM-DD
 * subdirectories and files matching `<source>-<8hex>-<stem>.(pdf|docx)`.
 */
export function pruneOldDocuments(
  archiveDir?: string,
  retentionDays?: number,
  now: Date = new Date()
): number {
  const days = resolveRetentionDays(retentionDays);
  const baseDir = path.resolve(resolveDocumentsArchiveDir(archiveDir));
  const homeDir = path.resolve(os.homedir());
  const fsRoot = path.parse(baseDir).root;

  if (baseDir === homeDir || baseDir === WORKER_ROOT_DIR || baseDir === fsRoot) {
    WorkerLogger.warn('Documents', `Refusing to prune unsafe archive directory: ${baseDir}`);
    return 0;
  }
  if (!fs.existsSync(baseDir)) return 0;

  const cutoffMs = now.getTime() - days * 24 * 60 * 60 * 1000;
  let removed = 0;

  for (const entry of fs.readdirSync(baseDir, { withFileTypes: true })) {
    if (!entry.isDirectory() || !DATE_FOLDER_RE.test(entry.name)) {
      continue;
    }
    const entryPath = path.join(baseDir, entry.name);
    for (const file of fs.readdirSync(entryPath, { withFileTypes: true })) {
      if (!file.isFile() || !ARCHIVED_FILE_RE.test(file.name)) {
        continue;
      }
      const filePath = path.join(entryPath, file.name);
      try {
        const stat = fs.statSync(filePath);
        if (stat.mtimeMs < cutoffMs) {
          fs.unlinkSync(filePath);
          removed++;
        }
      } catch {
        // ignore per-file stat/unlink errors
      }
    }
    try {
      if (fs.readdirSync(entryPath).length === 0) {
        fs.rmdirSync(entryPath);
      }
    } catch {
      // ignore
    }
  }

  return removed;
}

export function resolveDocumentsProfileDir(): string {
  const readerDir = path.resolve(getReaderSessionsDir());
  const dir = path.join(readerDir, 'chrome-profile-documents');
  if (!fs.existsSync(dir)) {
    fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
  }
  return dir;
}

export async function scanDocumentPortals(
  targets: DocumentPortalTarget[],
  knownUrls: string[],
  maxBytes: number,
  options: ScanDocumentOptions = {}
): Promise<ScanDocumentResult> {
  if (!targets.length) return { items: [], seededPortals: [], skippedUrls: [] };

  const knownSet = new Set(knownUrls.map((u) => u.trim()));
  const maxDocsPerTarget = options.maxDocsPerTarget ?? 25;
  const userDataDir = options.userDataDir || resolveDocumentsProfileDir();

  let conn: ChromeConnection | null = null;
  const items: DownloadedDocumentItem[] = [];
  const seededPortals: SeededPortalResult[] = [];
  const skippedUrls: string[] = [];

  try {
    conn = await connectOrLaunchChrome({
      headless: options.headless,
      skipCdp: true,
      userDataDir
    });

    const page = conn.context.pages()[0] || (await conn.context.newPage());

    for (const target of targets) {
      try {
        WorkerLogger.info('Documents', `Scanning document portal: ${target.source_name} (${target.portal_url})`);
        await page.goto(target.portal_url, { waitUntil: 'domcontentloaded', timeout: 45000 });
        await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});

        let challengeStuck = false;
        for (let i = 0; i < 6; i++) {
          const title = await page.title().catch(() => '');
          if (!/just a moment|attention required|cloudflare/i.test(title)) {
            challengeStuck = false;
            break;
          }
          challengeStuck = true;
          await page.waitForTimeout(2500);
        }
        if (challengeStuck) {
          const finalTitle = await page.title().catch(() => '');
          if (/just a moment|attention required|cloudflare/i.test(finalTitle)) {
            WorkerLogger.warn('Documents', `Cloudflare challenge did not clear on ${target.portal_url}`);
            continue;
          }
        }

        const links = await extractDocumentLinksFromPage(page, target.portal_url);

        if (target.seed) {
          const urls = links.map((l) => l.url);
          if (urls.length === 0) {
            WorkerLogger.warn('Documents', `First-run seed found 0 document links on ${target.source_name}; not marking as seeded`);
            continue;
          }
          WorkerLogger.info('Documents', `First-run seed on ${target.source_name}: recording ${urls.length} existing link(s) without downloading`);
          const seedEntry: SeededPortalResult = { portal_url: target.portal_url, urls };
          if (options.onSeed) {
            await options.onSeed(seedEntry);
          } else {
            seededPortals.push(seedEntry);
          }
          for (const u of urls) knownSet.add(u);
          continue;
        }

        const unseen = links.filter((l) => !knownSet.has(l.url)).slice(0, maxDocsPerTarget);
        WorkerLogger.info('Documents', `Found ${links.length} document links (${unseen.length} unseen) on ${target.source_name}`);

        for (const link of unseen) {
          try {
            const resp = await conn.context.request.get(link.url, { timeout: 30000 });
            if (!resp.ok()) {
              WorkerLogger.warn('Documents', `HTTP ${resp.status()} downloading ${link.url}`);
              if (resp.status() === 404 || resp.status() === 410) {
                skippedUrls.push(link.url);
                knownSet.add(link.url);
              }
              continue;
            }
            const buf = await resp.body();
            const contentType = resp.headers()['content-type'];
            if (!buf.length) {
              WorkerLogger.warn('Documents', `Empty 0-byte response for ${link.url}; will retry next scan`);
              continue;
            }
            if (buf.length > maxBytes) {
              WorkerLogger.warn('Documents', `Skipping ${link.url} (size=${buf.length}, max=${maxBytes})`);
              skippedUrls.push(link.url);
              knownSet.add(link.url);
              continue;
            }
            const detected = detectDocumentMagic(buf, link.url, contentType);
            if (!detected) {
              if (isTemporaryDownloadFailure(buf, contentType)) {
                WorkerLogger.warn('Documents', `Temporary HTML response for ${link.url}; will retry next scan`);
              } else {
                WorkerLogger.warn('Documents', `Skipping ${link.url}: unexpected file signature (not PDF or DOCX)`);
                skippedUrls.push(link.url);
                knownSet.add(link.url);
              }
              continue;
            }
            try {
              const savedPath = saveDocumentToDisk(buf, link.url, detected.filename, target.source_name, {
                archiveDir: options.archiveDir
              });
              WorkerLogger.info('Documents', `Saved document copy: ${savedPath}`);
            } catch (saveErr: any) {
              WorkerLogger.warn('Documents', `Could not save document copy for ${link.url}: ${saveErr.message}`);
            }
            const item: DownloadedDocumentItem = {
              url: link.url,
              title: link.title,
              source_name: target.source_name,
              portal_url: target.portal_url,
              mime: detected.mime,
              filename: detected.filename,
              content_b64: buf.toString('base64')
            };
            if (options.onItem) {
              await options.onItem(item);
            } else {
              items.push(item);
            }
            knownSet.add(link.url);
          } catch (dlErr: any) {
            WorkerLogger.warn('Documents', `Failed downloading ${link.url}: ${dlErr.message}`);
          }
        }
      } catch (targetErr: any) {
        WorkerLogger.warn('Documents', `Portal scan failed for ${target.portal_url}: ${targetErr.message}`);
      }
    }
  } finally {
    if (conn) {
      await conn.close().catch(() => {});
    }
    try {
      const days = resolveRetentionDays(options.retentionDays);
      const pruned = pruneOldDocuments(options.archiveDir, days);
      if (pruned > 0) {
        WorkerLogger.info('Documents', `Pruned ${pruned} archived document(s) older than ${days} days`);
      }
    } catch {
      // ignore pruning errors
    }
  }

  return { items, seededPortals, skippedUrls };
}
