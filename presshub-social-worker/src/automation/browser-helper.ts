import { chromium, Browser, BrowserContext, Page } from 'playwright';
import http from 'http';
import https from 'https';
import fs from 'fs';
import path from 'path';
import { WorkerLogger } from '../logger';
import {
  Platform,
  buildTwitterStorageState,
  buildTikTokStorageState,
  parseCookieExport,
  parseCookieHeader
} from './session-manager';

export {
  buildTwitterStorageState,
  buildTikTokStorageState,
  parseCookieExport,
  parseCookieHeader
};

export const STEALTH_ARGS = [
  '--remote-allow-origins=*',
  '--disable-blink-features=AutomationControlled',
  '--no-first-run',
  '--no-default-browser-check',
  '--disable-infobars',
  '--window-size=1280,900'
];

export const STEALTH_INIT_SCRIPT = `Object.defineProperty(navigator, 'webdriver', { get: () => undefined });`;

export const REAL_CHROME_USER_AGENT =
  'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36';

/** Replace `HeadlessChrome/` with `Chrome/` so headless requests keep the real OS & version. */
export function stripHeadlessFromUserAgent(userAgent: string): string {
  return userAgent.replace(/HeadlessChrome\//g, 'Chrome/');
}

let cachedHeadlessUserAgent: string | null = null;

/**
 * Probe the installed Chrome/Chromium once for its real User-Agent string and
 * strip `HeadlessChrome/` so headless mode matches the host OS and Chrome version.
 */
export async function resolveHeadlessUserAgent(): Promise<string> {
  if (cachedHeadlessUserAgent) return cachedHeadlessUserAgent;
  let browser: Browser | null = null;
  try {
    try {
      browser = await chromium.launch({ channel: 'chrome', headless: true, args: STEALTH_ARGS });
    } catch {
      browser = await chromium.launch({ headless: true, args: STEALTH_ARGS });
    }
    const ctx = await browser.newContext();
    const page = await ctx.newPage();
    const rawUa = (await page.evaluate('navigator.userAgent')) as string;
    await ctx.close();
    if (rawUa) {
      cachedHeadlessUserAgent = stripHeadlessFromUserAgent(rawUa);
      return cachedHeadlessUserAgent;
    }
    WorkerLogger.warn('Browser', 'Headless User-Agent probe returned empty string; using fallback without caching.');
    return REAL_CHROME_USER_AGENT;
  } catch (err: any) {
    WorkerLogger.warn('Browser', `Failed to probe headless User-Agent; using fallback without caching: ${err?.message || err}`);
    return REAL_CHROME_USER_AGENT;
  } finally {
    await browser?.close().catch(() => {});
  }
}

/**
 * Context options for launching Chrome: in headed mode, omit `userAgent` so the
 * installed Chrome sends its genuine OS/version User-Agent (matching
 * `navigator.platform`, `userAgentData`, TLS, and `login.ts`); in headless mode,
 * use `headlessUserAgent` (with `HeadlessChrome` stripped).
 */
export function buildLaunchContextOptions(
  headless: boolean,
  headlessUserAgent: string = REAL_CHROME_USER_AGENT
): { userAgent?: string; viewport: { width: number; height: number } | null } {
  return headless
    ? { userAgent: stripHeadlessFromUserAgent(headlessUserAgent), viewport: { width: 1280, height: 800 } }
    : { viewport: null };
}

export interface ChromeConnectionOptions {
  headless?: boolean;
  cdpUrl?: string;
  userDataDir?: string;
  storageState?: string;
  /**
   * Never attach to a running Chrome over CDP; always launch an isolated
   * browser. The social monitor uses this so reader-account cookies never
   * end up in the user's own Chrome profile.
   */
  skipCdp?: boolean;
  /**
   * When true, throw if the CDP endpoint is unreachable or fails instead of
   * falling back to launching a local Chrome (prevents conflicting profile locks).
   */
  requireCdp?: boolean;
}

/**
 * Resolves whether Chrome should run headless based on options and PRESSHUB_HEADLESS env var.
 * Defaults to false when running locally to avoid bot detection and allow visual observation.
 */
export function resolveHeadless(optionsHeadless?: boolean): boolean {
  if (typeof optionsHeadless === 'boolean') {
    return optionsHeadless;
  }
  if (process.env.PRESSHUB_HEADLESS !== undefined) {
    return process.env.PRESSHUB_HEADLESS.toLowerCase() === 'true';
  }
  return false;
}

export interface ChromeConnection {
  browser: Browser | null;
  context: BrowserContext;
  isExternalCdp: boolean;
  close: () => Promise<void>;
}

/**
 * Searches system standard paths to locate real installed Google Chrome executable.
 */
export function findChromeExecutable(): string | null {
  if (process.env.PRESSHUB_CHROME_BIN && fs.existsSync(process.env.PRESSHUB_CHROME_BIN)) {
    return process.env.PRESSHUB_CHROME_BIN;
  }
  if (process.env.CHROME_BIN && fs.existsSync(process.env.CHROME_BIN)) {
    return process.env.CHROME_BIN;
  }

  const platform = process.platform;
  const candidates: string[] = [];

  if (platform === 'win32') {
    const programFiles = process.env.PROGRAMFILES || 'C:\\Program Files';
    const programFilesX86 = process.env['PROGRAMFILES(X86)'] || 'C:\\Program Files (x86)';
    const localAppData =
      process.env.LOCALAPPDATA || path.join(process.env.USERPROFILE || '', 'AppData', 'Local');

    candidates.push(
      path.join(programFiles, 'Google', 'Chrome', 'Application', 'chrome.exe'),
      path.join(programFilesX86, 'Google', 'Chrome', 'Application', 'chrome.exe'),
      path.join(localAppData, 'Google', 'Chrome', 'Application', 'chrome.exe'),
      'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
      'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe'
    );
  } else if (platform === 'darwin') {
    candidates.push(
      '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
      `${process.env.HOME}/Applications/Google Chrome.app/Contents/MacOS/Google Chrome`
    );
  } else {
    // Linux
    candidates.push(
      '/usr/bin/google-chrome',
      '/usr/bin/google-chrome-stable',
      '/usr/bin/chromium',
      '/usr/bin/chromium-browser',
      '/snap/bin/chromium'
    );
  }

  for (const candidate of candidates) {
    if (fs.existsSync(candidate)) {
      return candidate;
    }
  }

  return null;
}

/**
 * Probes a CDP endpoint (e.g. http://127.0.0.1:9222) to determine if Chrome is running
 * with remote debugging active. Uses a fast timeout (default 500ms).
 */
export async function isCdpAvailable(
  endpoint: string = process.env.PRESSHUB_CHROME_CDP_URL || 'http://127.0.0.1:9222',
  timeoutMs: number = 500
): Promise<boolean> {
  return new Promise<boolean>((resolve) => {
    try {
      const cleanEndpoint = endpoint.replace(/\/$/, '');
      const versionUrl = cleanEndpoint.endsWith('/json/version')
        ? cleanEndpoint
        : `${cleanEndpoint}/json/version`;

      const parsedUrl = new URL(versionUrl);
      const transport = parsedUrl.protocol === 'https:' ? https : http;

      const req = transport.get(
        parsedUrl,
        {
          timeout: timeoutMs,
          headers: { Host: parsedUrl.host }
        },
        (res) => {
          resolve(res.statusCode === 200);
          res.resume();
        }
      );

      req.on('timeout', () => {
        req.destroy();
        resolve(false);
      });

      req.on('error', () => {
        resolve(false);
      });
    } catch {
      resolve(false);
    }
  });
}

const cdpConnectionCache = new Map<string, ChromeConnection>();

/**
 * Ensure an external CDP Chrome always has at least one open tab so closing a
 * scanner tab does not close the last window and exit Chrome on Linux.
 */
export async function ensureKeeperTab(conn: ChromeConnection): Promise<void> {
  if (!conn.isExternalCdp) return;
  try {
    if (conn.context.pages().length <= 1) {
      await conn.context.newPage();
    }
  } catch (err: any) {
    WorkerLogger.debug('Browser', `ensureKeeperTab failed: ${err?.message || err}`);
  }
}

/**
 * Check visible rendered text (`innerText`, not `textContent`) for a challenge
 * prompt so `<script>` JSON blobs (e.g. TikTok's `"captcha-ie"` chunk list) do
 * not false-trigger verification detection.
 */
export async function hasVisibleChallenge(page: Pick<Page, 'innerText'>, pattern: RegExp): Promise<boolean> {
  const body = (await page.innerText('body').catch(() => '')) || '';
  return pattern.test(body);
}

const SESSION_COOKIE_BY_FILE: Record<string, { url: string; name: string }> = {
  'tiktok-session.json': { url: 'https://www.tiktok.com', name: 'sessionid' },
  'twitter-session.json': { url: 'https://x.com', name: 'auth_token' },
  'facebook-session.json': { url: 'https://www.facebook.com', name: 'c_user' }
};

/**
 * Seed cookies from `storageState` into a Chrome context. When `userDataDir` is
 * given, records `.storage-seeded` so cookies are only seeded when the JSON file
 * is newer (preserving live cookies/challenges solved in the persistent Chrome).
 */
async function seedCookiesFromStorageState(
  context: BrowserContext,
  storageState?: string,
  userDataDir?: string,
  isExternalCdp = false
): Promise<void> {
  if (!storageState || !fs.existsSync(storageState)) return;
  try {
    const marker = userDataDir ? path.join(userDataDir, '.storage-seeded') : null;
    if (marker && fs.existsSync(marker)) {
      const stateMtime = fs.statSync(storageState).mtimeMs;
      const markerMtime = fs.statSync(marker).mtimeMs;
      if (stateMtime <= markerMtime) return;
    } else if (isExternalCdp && marker) {
      // First CDP attach without a marker: check this platform's own domain/cookie so
      // a shared CDP Chrome doesn't mistake another platform's cookie for this one.
      const check = SESSION_COOKIE_BY_FILE[path.basename(storageState)];
      const existing = check ? await context.cookies(check.url).catch(() => []) : [];
      const hasLiveSession = check ? existing.some((c) => c.name === check.name && Boolean(c.value)) : false;
      if (hasLiveSession) {
        if (fs.existsSync(userDataDir!)) {
          fs.writeFileSync(marker, String(Date.now()));
        }
        WorkerLogger.debug('Browser', 'Live CDP Chrome already has session cookies; skipping initial storageState seed');
        return;
      }
    }
    const raw = JSON.parse(fs.readFileSync(storageState, 'utf-8'));
    if (Array.isArray(raw?.cookies) && raw.cookies.length > 0) {
      await context.addCookies(raw.cookies);
      WorkerLogger.debug('Browser', `Seeded ${raw.cookies.length} storageState cookies into Chrome context`);
    }
    if (marker && fs.existsSync(userDataDir!)) {
      fs.writeFileSync(marker, String(Date.now()));
    }
  } catch (err: any) {
    WorkerLogger.warn('Browser', `Failed to seed storageState cookies from ${storageState}: ${err?.message || err}`);
  }
}

/**
 * Connects to a running Google Chrome instance via CDP, or launches the system's real
 * installed Google Chrome with stealth flags (falling back to bundled Chromium in CI).
 */
export async function connectOrLaunchChrome(
  options: ChromeConnectionOptions = {}
): Promise<ChromeConnection> {
  const headless = resolveHeadless(options.headless);
  const cdpTarget =
    options.cdpUrl || process.env.PRESSHUB_CHROME_CDP_URL || 'http://127.0.0.1:9222';

  // 1. First probe if Chrome CDP endpoint is running
  const hasCdp = options.skipCdp ? false : await isCdpAvailable(cdpTarget, options.requireCdp ? 2000 : 500);
  if (!hasCdp && options.requireCdp) {
    cdpConnectionCache.delete(cdpTarget);
    throw new Error(`Reader Chrome at ${cdpTarget} is unreachable`);
  }
  if (hasCdp) {
    const cached = cdpConnectionCache.get(cdpTarget);
    if (cached && cached.browser?.isConnected()) {
      await seedCookiesFromStorageState(cached.context, options.storageState, options.userDataDir, true);
      return cached;
    }
    cdpConnectionCache.delete(cdpTarget);

    try {
      WorkerLogger.info('Browser', `Connected to existing Chrome instance over CDP: ${cdpTarget}`);
      const browser = await chromium.connectOverCDP(cdpTarget);
      const contexts = browser.contexts();
      let context = contexts[0];
      if (!context) {
        const cdpContextOpts = buildLaunchContextOptions(
          headless,
          headless ? await resolveHeadlessUserAgent() : undefined
        );
        context = await browser.newContext(cdpContextOpts);
      }

      await context.addInitScript(STEALTH_INIT_SCRIPT);
      WorkerLogger.debug('Browser', 'Applied stealth initialization script to CDP context');

      await seedCookiesFromStorageState(context, options.storageState, options.userDataDir, true);

      const conn: ChromeConnection = {
        browser,
        context,
        isExternalCdp: true,
        close: async () => {
          // Keep the external CDP Chrome and cached connection alive across scans.
        }
      };
      browser.on('disconnected', () => {
        if (cdpConnectionCache.get(cdpTarget) === conn) {
          cdpConnectionCache.delete(cdpTarget);
        }
      });
      cdpConnectionCache.set(cdpTarget, conn);
      return conn;
    } catch (err: any) {
      if (options.requireCdp) {
        throw new Error(`Reader Chrome at ${cdpTarget} is unreachable (${err.message})`);
      }
      WorkerLogger.warn(
        'Browser',
        `CDP connection failed (${err.message}). Launching local Chrome...`
      );
    }
  }

  // 2. Otherwise launch real installed Google Chrome with stealth flags
  const headlessUa = headless ? await resolveHeadlessUserAgent() : undefined;
  const launchContextOpts = buildLaunchContextOptions(headless, headlessUa);

  if (options.userDataDir) {
    WorkerLogger.info('Browser', `Launching persistent Chrome context (userDataDir: ${options.userDataDir}, headless: ${headless})...`);
    let context: BrowserContext;
    try {
      context = await chromium.launchPersistentContext(options.userDataDir, {
        channel: 'chrome',
        headless,
        ignoreDefaultArgs: ['--enable-automation'],
        args: STEALTH_ARGS,
        ...launchContextOpts
      });
    } catch {
      // Fallback to default Chromium if channel 'chrome' is absent (e.g. CI)
      context = await chromium.launchPersistentContext(options.userDataDir, {
        headless,
        ignoreDefaultArgs: ['--enable-automation'],
        args: STEALTH_ARGS,
        ...launchContextOpts
      });
    }

    await context.addInitScript(STEALTH_INIT_SCRIPT);

    await seedCookiesFromStorageState(context, options.storageState, options.userDataDir);

    return {
      browser: context.browser(),
      context,
      isExternalCdp: false,
      close: async () => {
        try {
          await context.close();
        } catch {}
      }
    };
  }

  // Non-persistent launch
  WorkerLogger.info('Browser', `Launching Google Chrome (headless: ${headless}, storageState: ${options.storageState ? path.basename(options.storageState) : 'none'})...`);
  let browser: Browser;
  try {
    browser = await chromium.launch({
      channel: 'chrome',
      headless,
      ignoreDefaultArgs: ['--enable-automation'],
      args: STEALTH_ARGS
    });
  } catch {
    // Fallback to default Chromium if channel 'chrome' is absent (e.g. CI)
    browser = await chromium.launch({
      headless,
      ignoreDefaultArgs: ['--enable-automation'],
      args: STEALTH_ARGS
    });
  }

  const contextOptions: any = {
    ...launchContextOpts
  };
  if (options.storageState && fs.existsSync(options.storageState)) {
    contextOptions.storageState = options.storageState;
    WorkerLogger.debug('Browser', `Using storageState file: ${options.storageState}`);
  }

  const context = await browser.newContext(contextOptions);
  await context.addInitScript(STEALTH_INIT_SCRIPT);

  return {
    browser,
    context,
    isExternalCdp: false,
    close: async () => {
      try {
        await context.close();
      } catch {}
      try {
        await browser.close();
      } catch {}
    }
  };
}

/**
 * Connects to running Chrome over CDP and extracts cookies/storageState for the given platform.
 */
export async function extractSessionFromCdp(
  platform: Platform,
  cdpUrl: string = process.env.PRESSHUB_CHROME_CDP_URL || 'http://127.0.0.1:9222'
): Promise<{ success: boolean; cookieCount: number; state?: any; error?: string }> {
  try {
    WorkerLogger.info('Browser', `Extracting ${platform} session from CDP endpoint: ${cdpUrl}...`);
    const isAvail = await isCdpAvailable(cdpUrl, 1000);
    if (!isAvail) {
      const errMsg = `CDP endpoint not reachable at ${cdpUrl}`;
      WorkerLogger.warn('Browser', errMsg);
      return { success: false, cookieCount: 0, error: errMsg };
    }

    const browser = await chromium.connectOverCDP(cdpUrl);
    const contexts = browser.contexts();
    const context = contexts[0] || (await browser.newContext());

    const storageState = await context.storageState();
    const cookies = storageState.cookies || [];

    let hasEssentialCookies = false;
    let missingNote = '';

    if (platform === 'twitter') {
      hasEssentialCookies = cookies.some((c) => c.name === 'auth_token');
      if (!hasEssentialCookies) {
        missingNote = 'No "auth_token" cookie found in Chrome session for x.com / twitter.com';
      }
    } else if (platform === 'tiktok') {
      hasEssentialCookies = cookies.some((c) => c.name === 'sessionid' || c.name === 'sessionid_ss');
      if (!hasEssentialCookies) {
        missingNote = 'No "sessionid" cookie found in Chrome session for tiktok.com';
      }
    } else if (platform === 'facebook') {
      hasEssentialCookies = cookies.some((c) => c.name === 'c_user' || c.name === 'xs');
      if (!hasEssentialCookies) {
        missingNote = 'No "c_user" or "xs" cookie found in Chrome session for facebook.com';
      }
    } else if (platform === 'instagram') {
      hasEssentialCookies = cookies.some((c) => c.name === 'sessionid');
      if (!hasEssentialCookies) {
        missingNote = 'No "sessionid" cookie found in Chrome session for instagram.com';
      }
    } else {
      hasEssentialCookies = cookies.length > 0;
    }

    if (!hasEssentialCookies) {
      const errMsg = missingNote || `No valid session cookies found for ${platform}`;
      WorkerLogger.warn('Browser', `CDP session extraction incomplete: ${errMsg} (Total cookies: ${cookies.length})`);
      return {
        success: false,
        cookieCount: cookies.length,
        state: storageState,
        error: errMsg
      };
    }

    WorkerLogger.info('Browser', `Successfully extracted session cookies for ${platform} via CDP (${cookies.length} cookies)`);
    return {
      success: true,
      cookieCount: cookies.length,
      state: storageState
    };
  } catch (err: any) {
    const errMsg = `Failed to extract session over CDP: ${err.message}`;
    WorkerLogger.error('Browser', errMsg, err);
    return {
      success: false,
      cookieCount: 0,
      error: errMsg
    };
  }
}
