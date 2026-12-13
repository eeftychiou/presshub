import os from 'os';
import path from 'path';
import { Page } from 'playwright';
import { connectOrLaunchChrome, ChromeConnection } from '../automation/browser-helper';
import { WorkerLogger } from '../logger';

export interface DocumentPortalTarget {
  source_id?: string;
  source_name: string;
  portal_url: string;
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

export interface ScanDocumentOptions {
  headless?: boolean;
  userDataDir?: string;
  maxDocsPerTarget?: number;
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

function inferMimeAndFilename(url: string, contentTypeHeader?: string): { mime: string; filename: string } {
  let filename = 'document.pdf';
  try {
    const pathname = new URL(url).pathname;
    const base = path.basename(pathname);
    if (base) filename = decodeURIComponent(base);
  } catch {
    // keep default
  }

  const ct = (contentTypeHeader || '').toLowerCase();
  if (ct.includes('wordprocessingml') || /\.docx(\?|$)/i.test(url)) {
    return {
      mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
      filename: filename.endsWith('.docx') ? filename : `${filename}.docx`
    };
  }
  return {
    mime: 'application/pdf',
    filename: filename.endsWith('.pdf') ? filename : `${filename}.pdf`
  };
}

export async function scanDocumentPortals(
  targets: DocumentPortalTarget[],
  knownUrls: string[],
  maxBytes: number,
  options: ScanDocumentOptions = {}
): Promise<DownloadedDocumentItem[]> {
  if (!targets.length) return [];

  const knownSet = new Set(knownUrls.map((u) => u.trim()));
  const maxDocsPerTarget = options.maxDocsPerTarget ?? 25;
  const userDataDir =
    options.userDataDir || path.join(os.homedir(), '.presshub-social-worker', 'chrome-profile-documents');

  let conn: ChromeConnection | null = null;
  const items: DownloadedDocumentItem[] = [];

  try {
    conn = await connectOrLaunchChrome({
      headless: options.headless ?? true,
      skipCdp: true,
      userDataDir
    });

    const page = conn.context.pages()[0] || (await conn.context.newPage());

    for (const target of targets) {
      try {
        WorkerLogger.info('Documents', `Scanning document portal: ${target.source_name} (${target.portal_url})`);
        await page.goto(target.portal_url, { waitUntil: 'domcontentloaded', timeout: 45000 });
        await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});

        // Give Cloudflare JS challenge a brief moment if present.
        for (let i = 0; i < 6; i++) {
          const title = await page.title().catch(() => '');
          if (!/just a moment|attention required|cloudflare/i.test(title)) {
            break;
          }
          await page.waitForTimeout(2500);
        }

        const links = await extractDocumentLinksFromPage(page, target.portal_url);
        const unseen = links.filter((l) => !knownSet.has(l.url)).slice(0, maxDocsPerTarget);
        WorkerLogger.info('Documents', `Found ${links.length} document links (${unseen.length} unseen) on ${target.source_name}`);

        for (const link of unseen) {
          try {
            const resp = await conn.context.request.get(link.url, { timeout: 30000 });
            if (!resp.ok()) {
              WorkerLogger.warn('Documents', `HTTP ${resp.status()} downloading ${link.url}`);
              continue;
            }
            const buf = await resp.body();
            if (!buf.length || buf.length > maxBytes) {
              WorkerLogger.warn('Documents', `Skipping ${link.url} (size=${buf.length}, max=${maxBytes})`);
              continue;
            }
            const { mime, filename } = inferMimeAndFilename(link.url, resp.headers()['content-type']);
            items.push({
              url: link.url,
              title: link.title,
              source_name: target.source_name,
              portal_url: target.portal_url,
              mime,
              filename,
              content_b64: buf.toString('base64')
            });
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
  }

  return items;
}
