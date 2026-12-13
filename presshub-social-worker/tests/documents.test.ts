import { dedupeDocumentLinks, DownloadedDocumentItem } from '../src/documents/scanner';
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
    expect(res).toEqual({ ran: false, ingested: 0 });
    expect(scanMock).not.toHaveBeenCalled();
  });

  test('DocumentPortalClient.runOnce scans due targets and posts items to ingest', async () => {
    const uploaded: DownloadedDocumentItem[] = [
      {
        url: 'https://www.parliament.cy/images/media/redirectfile/plenary.pdf',
        title: 'Ημερήσια Διάταξη Ολομέλειας',
        source_name: 'Βουλή - Ολομέλεια',
        portal_url: 'https://www.parliament.cy/el/plenary',
        mime: 'application/pdf',
        filename: 'plenary.pdf',
        content_b64: Buffer.from('%PDF-1.4').toString('base64')
      }
    ];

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
        json: async () => ({ added: 1, skipped: 0, errors: [] })
      });

    const scanMock = jest.fn().mockResolvedValue(uploaded);

    const client = new DocumentPortalClient({
      wpUrl: 'https://example.test/',
      workerSecret: 'secret123',
      fetchFn: fetchMock as unknown as typeof fetch,
      scanFn: scanMock
    });

    const res = await client.runOnce();
    expect(res).toEqual({ ran: true, ingested: 1 });
    expect(scanMock).toHaveBeenCalledWith(
      [{ source_name: 'Βουλή - Ολομέλεια', portal_url: 'https://www.parliament.cy/el/plenary' }],
      ['https://www.parliament.cy/old.pdf'],
      1000000
    );
    expect(fetchMock).toHaveBeenNthCalledWith(
      2,
      'https://example.test/wp-json/presshub-social/v1/documents/ingest',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({ items: uploaded })
      })
    );
  });
});
