import fs from 'fs';
import os from 'os';
import path from 'path';
import {
  dedupeDocumentLinks,
  detectDocumentMagic,
  DownloadedDocumentItem,
  isTemporaryDownloadFailure,
  pruneOldDocuments,
  saveDocumentToDisk
} from '../src/documents/scanner';
import { DocumentPortalClient } from '../src/documents/document-client';

describe('Document Portal Scanner & Client', () => {
  test('dedupeDocumentLinks filters non-doc URLs and joins duplicate URL labels', () => {
    const out = dedupeDocumentLinks([
      { url: 'https://www.parliament.cy/el/home', text: 'Home' },
      { url: 'https://www.parliament.cy/images/media/redirectfile/comm.pdf', text: 'Επιτροπή Οικονομικών' },
      { url: 'https://www.parliament.cy/images/media/redirectfile/comm.pdf', text: 'Συνεδρία 14/12/2026' },
      { url: 'https://www.parliament.cy/files/agenda.docx?v=1', text: 'Ημερήσια Διάταξη' },
      { url: 'mailto:info@parliament.cy', text: 'Email' }
    ]);

    expect(out).toEqual([
      {
        url: 'https://www.parliament.cy/images/media/redirectfile/comm.pdf',
        title: 'Επιτροπή Οικονομικών — Συνεδρία 14/12/2026'
      },
      {
        url: 'https://www.parliament.cy/files/agenda.docx?v=1',
        title: 'Ημερήσια Διάταξη'
      }
    ]);
  });

  test('detectDocumentMagic accepts PDF and DOCX magic bytes and rejects HTML', () => {
    expect(detectDocumentMagic(Buffer.from('%PDF-1.4\n...'), 'https://example.test/a.pdf')).toEqual({
      mime: 'application/pdf',
      filename: 'a.pdf'
    });
    expect(detectDocumentMagic(Buffer.from([0x50, 0x4b, 0x03, 0x04]), 'https://example.test/b.docx')).toEqual({
      mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
      filename: 'b.docx'
    });
    expect(detectDocumentMagic(Buffer.from('<html><body>Challenge</body></html>'), 'https://example.test/c.pdf', 'text/html')).toBeNull();
  });

  test('isTemporaryDownloadFailure treats 0-byte and HTML responses as temporary, non-HTML as permanent', () => {
    expect(isTemporaryDownloadFailure(Buffer.alloc(0))).toBe(true);
    expect(isTemporaryDownloadFailure(Buffer.from('<!DOCTYPE html><html></html>'), 'text/html')).toBe(true);
    expect(isTemporaryDownloadFailure(Buffer.from('  <html>Challenge</html>'), 'application/octet-stream')).toBe(true);
    expect(isTemporaryDownloadFailure(Buffer.from([0x89, 0x50, 0x4e, 0x47]), 'image/png')).toBe(false);
  });

  test('saveDocumentToDisk archives verified files by date without collisions', () => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'presshub-doc-archive-'));
    try {
      const now = new Date('2026-12-13T19:40:00Z');
      const p1 = saveDocumentToDisk(Buffer.from('%PDF-1.4 one'), 'https://www.parliament.cy/a/agenda.pdf', 'agenda.pdf', 'Parliament Session', {
        archiveDir: tmpDir,
        now
      });
      const p2 = saveDocumentToDisk(Buffer.from('%PDF-1.4 two'), 'https://www.parliament.cy/b/agenda.pdf', 'agenda.pdf', 'Parliament Session', {
        archiveDir: tmpDir,
        now
      });

      expect(p1).not.toEqual(p2);
      expect(p1).toContain(path.join(tmpDir, '2026-12-13'));
      expect(fs.readFileSync(p1).toString()).toBe('%PDF-1.4 one');
      expect(fs.readFileSync(p2).toString()).toBe('%PDF-1.4 two');
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  test('pruneOldDocuments deletes only old archived PDF/DOCX in YYYY-MM-DD folders and preserves unrelated files', () => {
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'presshub-doc-prune-'));
    try {
      const now = new Date('2026-12-13T19:40:00Z');
      const oldDate = new Date(now.getTime() - 181 * 24 * 60 * 60 * 1000);
      const oldPath = saveDocumentToDisk(Buffer.from('%PDF-1.4 old'), 'https://www.parliament.cy/old.pdf', 'old.pdf', 'Parliament', {
        archiveDir: tmpDir,
        now: oldDate
      });
      fs.utimesSync(oldPath, oldDate, oldDate);

      // Unrelated old files that MUST NOT be deleted:
      const looseTopFile = path.join(tmpDir, '.env');
      fs.writeFileSync(looseTopFile, 'SECRET=1');
      fs.utimesSync(looseTopFile, oldDate, oldDate);

      const nonDateDir = path.join(tmpDir, 'sessions-reader');
      fs.mkdirSync(nonDateDir, { recursive: true });
      const nonDateFile = path.join(nonDateDir, 'x-session.json');
      fs.writeFileSync(nonDateFile, '{}');
      fs.utimesSync(nonDateFile, oldDate, oldDate);

      const nonArchivedInDateDir = path.join(path.dirname(oldPath), 'notes.txt');
      fs.writeFileSync(nonArchivedInDateDir, 'keep me');
      fs.utimesSync(nonArchivedInDateDir, oldDate, oldDate);

      const freshPath = saveDocumentToDisk(Buffer.from('%PDF-1.4 new'), 'https://www.parliament.cy/new.pdf', 'new.pdf', 'Parliament', {
        archiveDir: tmpDir,
        now
      });

      const pruned = pruneOldDocuments(tmpDir, 180, now);
      expect(pruned).toBe(1);
      expect(fs.existsSync(oldPath)).toBe(false);
      expect(fs.existsSync(looseTopFile)).toBe(true);
      expect(fs.existsSync(nonDateFile)).toBe(true);
      expect(fs.existsSync(nonArchivedInDateDir)).toBe(true);
      expect(fs.existsSync(freshPath)).toBe(true);
    } finally {
      fs.rmSync(tmpDir, { recursive: true, force: true });
    }
  });

  test('DocumentPortalClient.runOnce skips scan when not due', async () => {
    const fetchMock = jest.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ due: false, targets: [] })
    });
    const scanMock = jest.fn();

    const client = new DocumentPortalClient({
      wpUrl: 'https://example.test',
      workerSecret: 'secret123',
      fetchFn: fetchMock as unknown as typeof fetch,
      scanFn: scanMock
    });

    const res = await client.runOnce();
    expect(res).toEqual({ ran: false, ingested: 0, seeded: 0 });
    expect(scanMock).not.toHaveBeenCalled();
  });

  test('DocumentPortalClient.runOnce seeds first-run portals and uploads one document per request', async () => {
    const doc1: DownloadedDocumentItem = {
      url: 'https://www.parliament.cy/images/media/redirectfile/plenary1.pdf',
      title: 'Ημερήσια Διάταξη 1',
      source_name: 'Βουλή - Ολομέλεια',
      portal_url: 'https://www.parliament.cy/el/plenary',
      mime: 'application/pdf',
      filename: 'plenary1.pdf',
      content_b64: Buffer.from('%PDF-1.4').toString('base64')
    };
    const doc2: DownloadedDocumentItem = {
      ...doc1,
      url: 'https://www.parliament.cy/images/media/redirectfile/plenary2.pdf',
      title: 'Ημερήσια Διάταξη 2',
      filename: 'plenary2.pdf'
    };

    const fetchMock = jest
      .fn()
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({
          due: true,
          targets: [{ source_name: 'Βουλή - Ολομέλεια', portal_url: 'https://www.parliament.cy/el/plenary' }],
          known_urls: ['https://www.parliament.cy/old.pdf'],
          max_bytes: 1000000
        })
      })
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({ seeded: 3 })
      })
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({ added: 1, skipped: 0, errors: [] })
      })
      .mockResolvedValueOnce({
        ok: false,
        status: 502
      })
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({ added: 0, skipped: 0, errors: [] })
      });

    const scanMock = jest.fn(async (_targets, _known, _max, opts) => {
      await opts?.onSeed?.({ portal_url: 'https://www.parliament.cy/el/comm', urls: ['https://a.pdf', 'https://b.pdf', 'https://c.pdf'] });
      await opts?.onItem?.(doc1);
      await opts?.onItem?.(doc2);
      return {
        items: [],
        seededPortals: [],
        skippedUrls: ['https://www.parliament.cy/bad.html']
      };
    });

    const client = new DocumentPortalClient({
      wpUrl: 'https://example.test/',
      workerSecret: 'secret123',
      fetchFn: fetchMock as unknown as typeof fetch,
      scanFn: scanMock
    });

    const res = await client.runOnce();
    expect(res).toEqual({ ran: true, ingested: 1, seeded: 3 });

    // Call 1: targets GET uses X-PressHub-Secret and Bearer auth
    expect(fetchMock).toHaveBeenNthCalledWith(
      1,
      'https://example.test/wp-json/presshub-social/v1/documents/targets',
      expect.objectContaining({
        method: 'GET',
        headers: expect.objectContaining({
          'X-PressHub-Secret': 'secret123',
          Authorization: 'Bearer secret123'
        })
      })
    );

    // Call 2: seed_only
    expect(fetchMock).toHaveBeenNthCalledWith(
      2,
      'https://example.test/wp-json/presshub-social/v1/documents/ingest',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({
          seed_only: true,
          portal_url: 'https://www.parliament.cy/el/comm',
          urls: ['https://a.pdf', 'https://b.pdf', 'https://c.pdf'],
          mark_scan_done: false
        })
      })
    );
    // Call 3: doc1 alone
    expect(fetchMock).toHaveBeenNthCalledWith(
      3,
      'https://example.test/wp-json/presshub-social/v1/documents/ingest',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({ items: [doc1], mark_scan_done: false })
      })
    );
    // Call 4: doc2 alone
    expect(fetchMock).toHaveBeenNthCalledWith(
      4,
      'https://example.test/wp-json/presshub-social/v1/documents/ingest',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({ items: [doc2], mark_scan_done: false })
      })
    );
    // Call 5: mark_scan_done + skip_urls
    expect(fetchMock).toHaveBeenNthCalledWith(
      5,
      'https://example.test/wp-json/presshub-social/v1/documents/ingest',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({ items: [], skip_urls: ['https://www.parliament.cy/bad.html'], mark_scan_done: true })
      })
    );
  });
});
