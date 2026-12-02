/// <reference lib="dom" />
/**
 * Diagnostic: what X returns to the monitor and trending scans. It opens the X List
 * (from the monitor plan), one monitored profile and two searches with the same
 * session the worker uses, records every X API response (operation name, status,
 * whether the body could be read, how many posts the worker's parser finds in it)
 * and how many tweets the page shows, then writes output/probe-x/report.json with
 * screenshots and the raw response bodies. It only reads: nothing is posted, liked
 * or followed, and nothing is sent to WordPress.
 *   npx ts-node scripts/probe-x.ts
 */
import fs from 'fs';
import path from 'path';
import type { Response } from 'playwright';
import { loadEnv } from '../src/config';
import { connectOrLaunchChrome } from '../src/automation/browser-helper';
import { resolveReaderSession } from '../src/monitor/scanner';
import { parseXGraphql } from '../src/monitor/parsers';
import { SocialMonitor } from '../src/monitor/monitor-client';

const OUT = path.resolve(process.cwd(), 'output', 'probe-x');

function sleep(ms: number) {
  return new Promise((r) => setTimeout(r, ms));
}

function shape(v: any, depth = 0): any {
  if (depth > 5 || v === null || typeof v !== 'object') return typeof v;
  if (Array.isArray(v)) return v.length ? [shape(v[0], depth + 1)] : [];
  const o: any = {};
  for (const k of Object.keys(v).slice(0, 25)) o[k] = shape(v[k], depth + 1);
  return o;
}

async function main() {
  loadEnv();
  fs.mkdirSync(OUT, { recursive: true });
  const wpUrl = process.env.PRESSHUB_WP_URL || process.env.WP_URL || '';
  const secret = process.env.PRESSHUB_WORKER_SECRET || process.env.WORKER_SECRET || '';
  let listUrl = '';
  let profileUrl = '';
  try {
    const plan: any = await new SocialMonitor({ wpUrl, workerSecret: secret }).fetchPlan(false);
    listUrl = plan?.x_list_url || '';
    profileUrl = (plan?.targets || []).find((t: any) => t.platform === 'x')?.url || '';
  } catch (e: any) {
    console.log('Could not read the monitor plan:', e.message);
  }
  const since = new Date(Date.now() - 2 * 86400000).toISOString().slice(0, 10);
  const pages = [
    listUrl && { label: 'list', url: listUrl },
    profileUrl && { label: 'profile', url: profileUrl },
    { label: 'search-greek', url: 'https://x.com/search?q=' + encodeURIComponent(`(Κύπρος OR Λευκωσία) lang:el -filter:replies -filter:retweets since:${since}`) + '&src=typed_query&f=top' },
    { label: 'search-english', url: 'https://x.com/search?q=' + encodeURIComponent(`(Cyprus OR Nicosia) -filter:replies -filter:retweets since:${since}`) + '&src=typed_query&f=top' }
  ].filter(Boolean) as { label: string; url: string }[];

  const session = resolveReaderSession('x');
  const conn = await connectOrLaunchChrome({ skipCdp: true, storageState: session });
  const report: any = { session: session ? path.basename(path.dirname(session)) + '/' + path.basename(session) : 'none', pages: [] };

  for (const pg of pages) {
    const page = await conn.context.newPage();
    const seen = new Set<Response>();
    const responses: any[] = [];
    const pending: Promise<void>[] = [];
    let n = 0;
    const onRes = (where: string) => (res: Response) => {
      const u = res.url();
      const rt = res.request().resourceType();
      if (!/graphql|\/api\//i.test(u) && rt !== 'fetch' && rt !== 'xhr') return;
      if (/\.(png|jpe?g|webp|gif|mp4|m3u8|ts|woff2?|css|js)(\?|$)/i.test(u)) return;
      const dup = seen.has(res);
      seen.add(res);
      const op = (/\/graphql\/[^/]+\/([A-Za-z0-9_]+)/.exec(u) || [])[1] || u.split('?')[0].slice(0, 120);
      const entry: any = { where, dup, op, rt, host: (/^https?:\/\/([^/]+)/.exec(u) || [])[1], status: res.status(), type: res.headers()['content-type'] || '', fromSW: res.fromServiceWorker() };
      responses.push(entry);
      if (dup || res.status() >= 300) return;
      const file = `${pg.label}-${++n}-${op.replace(/[^A-Za-z0-9_]+/g, '_').slice(-60)}.json`;
      pending.push(
        Promise.race([res.text(), sleep(10000).then(() => { throw new Error('body timeout'); })])
          .then((body: any) => {
            entry.bytes = body.length;
            fs.writeFileSync(path.join(OUT, file), body);
            entry.file = file;
            try {
              const json = JSON.parse(body);
              entry.parsed = parseXGraphql(json, 50 * 1024 * 1024).length;
              entry.shape = shape(json?.data);
              if (json?.errors) entry.errors = json.errors.map((e: any) => e.message).slice(0, 3);
            } catch (e: any) {
              entry.parseError = e.message;
            }
          })
          .catch((e: any) => {
            entry.bodyError = e.message;
          })
      );
    };
    page.on('response', onRes('page'));
    const ctxListener = onRes('context');
    conn.context.on('response', ctxListener);
    const row: any = { label: pg.label, url: pg.url };
    try {
      await page.goto(pg.url, { waitUntil: 'domcontentloaded', timeout: 45000 });
      await sleep(7000);
      for (let i = 0; i < 3; i++) {
        await page.mouse.wheel(0, 2500).catch(() => {});
        await sleep(3000);
      }
      await Promise.all(pending);
      row.landed = page.url();
      row.title = await page.title().catch(() => '');
      row.articles = await page.evaluate(() => document.querySelectorAll('article[data-testid="tweet"]').length).catch(() => -1);
      row.dom = await page.evaluate(() => {
        const ids: Record<string, number> = {};
        document.querySelectorAll('[data-testid]').forEach((e) => {
          const k = e.getAttribute('data-testid') || '';
          ids[k] = (ids[k] || 0) + 1;
        });
        const time = document.querySelector('a[href*="/status/"] time') || document.querySelector('time');
        let box: Element | null = time;
        for (let i = 0; i < 12 && box && box.parentElement; i++) {
          box = box.parentElement;
          if ((box.textContent || '').length > 150 && box.querySelectorAll('a[href*="/status/"]').length) break;
        }
        return {
          testids: ids,
          articles: document.querySelectorAll('article').length,
          statusLinks: document.querySelectorAll('a[href*="/status/"]').length,
          times: document.querySelectorAll('time').length,
          firstTweetHtml: box ? box.outerHTML.slice(0, 6000) : ''
        };
      }).catch((e: any) => ({ error: String(e) }));
      row.bodyText = ((await page.textContent('body').catch(() => '')) || '').replace(/\s+/g, ' ').slice(0, 600);
      await page.screenshot({ path: path.join(OUT, `${pg.label}.png`) }).catch(() => {});
    } catch (e: any) {
      row.error = e.message;
    } finally {
      conn.context.off('response', ctxListener);
      await page.close().catch(() => {});
    }
    row.responses = responses;
    report.pages.push(row);
    console.log(`${pg.label}: ${row.articles} tweet(s) on the page; API: ${responses.filter((r) => !r.dup).map((r) => `${r.op}(${r.status}${r.parsed !== undefined ? ', parsed ' + r.parsed : ''}${r.bodyError ? ', ' + r.bodyError : ''})`).join(' ')}`);
  }
  await conn.close().catch(() => {});
  fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2));
  console.log('Report written to', path.join(OUT, 'report.json'));
  process.exit(0);
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
