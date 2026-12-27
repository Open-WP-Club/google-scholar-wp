import { describe, test } from 'node:test';
import assert from 'node:assert/strict';
import { buildBookmarklet } from '../../scripts/build-bookmarklet.mjs';
import { createWindow, prepareBookmarklet, readAsset, readFixture, waitFor } from './helpers.mjs';

const PROFILE_URL = 'https://scholar.google.com/citations?user=test123ABC&hl=en';

/** Publications table page with `count` rows numbered from `from`. */
function publicationsPage(from, count, authors = 'A Author, B Author') {
  let rows = '';
  for (let i = from; i < from + count; i++) {
    rows += `<tr class="gsc_a_tr"><td><a class="gsc_a_at" href="/citations?view_op=view_citation&amp;citation_for_view=test123ABC:${i}">Paper ${i}</a>`
      + `<div class="gs_gray">${authors}</div><div class="gs_gray">Venue ${i}</div></td>`
      + `<td><a class="gsc_a_ac gs_ibl" href="/scholar?cites=${i}">${i}</a></td>`
      + `<td><span class="gsc_a_h gsc_a_hc gs_ibl">2020</span></td></tr>`;
  }
  return `<html><body><table><tbody>${rows}</tbody></table></body></html>`;
}

/**
 * Run a bookmarklet on a Scholar page in jsdom. `pages` maps cstart offsets
 * to HTML (or an HTTP status number); other URLs are served from `extra`.
 */
function run(code, { url = PROFILE_URL, html = readFixture('scholar-profile-main.html'), pages = {}, extra = {}, clipboard = true } = {}) {
  const window = createWindow(html, url);
  const requests = [];
  const copied = [];

  window.fetch = async (requestUrl) => {
    requests.push(requestUrl);
    const start = new URL(requestUrl).searchParams.get('cstart');
    const body = start !== null ? (pages[start] ?? publicationsPage(0, 0)) : extra[requestUrl];
    const status = typeof body === 'number' ? body : (body === undefined ? 404 : 200);
    return { ok: status === 200, status, text: async () => (typeof body === 'string' ? body : '') };
  };
  Object.defineProperty(window.navigator, 'clipboard', {
    configurable: true,
    value: {
      writeText: async (text) => {
        if (!clipboard) {
          throw new Error('denied');
        }
        copied.push(text);
      },
    },
  });
  window.document.execCommand = () => false;

  window.eval(code);

  const notice = () => window.document.getElementById('wp-scholar-bookmarklet-notice');
  return { window, requests, copied, notice };
}

const finished = (ctx) => waitFor(() => {
  const text = ctx.notice()?.textContent ?? '';
  return /Copied|went wrong|Copy data/.test(text) && text;
});

const variants = {
  source: (options) => prepareBookmarklet(readAsset('assets/js/scholar-bookmarklet.js'), options),
  minified: (options) => prepareBookmarklet(readAsset('assets/js/scholar-bookmarklet.min.js'), options),
};

test('committed minified bookmarklet matches the build output (run `npm run build`)', async () => {
  assert.equal(readAsset('assets/js/scholar-bookmarklet.min.js'), await buildBookmarklet());
});

for (const [name, build] of Object.entries(variants)) {
  describe(`bookmarklet (${name})`, () => {
    test('copies profile data in the shape Scraper::import_from_bookmarklet_json() accepts', async () => {
      const ctx = run(build(), { pages: { 0: readFixture('scholar-profile-publications.html') } });
      await finished(ctx);

      assert.equal(ctx.copied.length, 1);
      const data = JSON.parse(ctx.copied[0]);
      assert.equal(data.profile_id, 'test123ABC');
      assert.equal(data.name, 'John Researcher');
      assert.equal(data.publications.length, 4);
      for (const pub of data.publications) {
        assert.equal(typeof pub.title, 'string');
        assert.match(pub.google_scholar_url, /^https:\/\/scholar\.google\.com\/citations\?/);
        assert.ok('year' in pub && 'citations_url' in pub);
        assert.equal(typeof pub.citations, 'number');
      }
      assert.equal(data.coauthors.length, 2);
      assert.equal(typeof data.citations.total, 'number');
    });

    test('follows pagination until a short page', async () => {
      const ctx = run(build(), { pages: { 0: publicationsPage(0, 20), 20: publicationsPage(20, 5) } });
      await finished(ctx);

      assert.equal(JSON.parse(ctx.copied[0]).publications.length, 25);
      assert.equal(ctx.requests.length, 2);
    });

    test('stops at the configured maximum', async () => {
      const ctx = run(build({ maxPublications: 30 }), {
        pages: { 0: publicationsPage(0, 20), 20: publicationsPage(20, 20), 40: publicationsPage(40, 20) },
      });
      await finished(ctx);

      assert.equal(JSON.parse(ctx.copied[0]).publications.length, 30);
      assert.equal(ctx.requests.length, 2, 'no request past the maximum');
    });

    test('reports an HTTP error instead of copying partial data', async () => {
      const ctx = run(build(), { pages: { 0: publicationsPage(0, 20), 20: 429 } });
      const message = await finished(ctx);

      assert.match(message, /HTTP 429/);
      assert.equal(ctx.copied.length, 0);
    });

    test('refuses to run outside a profile page', async () => {
      const ctx = run(build(), { url: 'https://scholar.google.com/scholar?q=test' });

      assert.match(ctx.notice().textContent, /Open your own Google Scholar profile page/);
      assert.equal(ctx.requests.length, 0);
    });

    test('expands truncated author lists when enabled', async () => {
      const citationUrl = 'https://scholar.google.com/citations?view_op=view_citation&citation_for_view=test123ABC:0';
      const ctx = run(build({ expandAuthors: true }), {
        pages: { 0: publicationsPage(0, 1, 'A Vaswani, N Shazeer…') },
        extra: { [citationUrl]: readFixture('scholar-citation-detail.html') },
      });
      await finished(ctx);

      const [pub] = JSON.parse(ctx.copied[0]).publications;
      assert.equal(pub.authors_full, true);
      assert.match(pub.authors, /I Polosukhin/);
    });

    test('falls back to a copy panel when the clipboard is blocked', async () => {
      const ctx = run(build(), { pages: { 0: publicationsPage(0, 2) }, clipboard: false });
      await finished(ctx);

      const textarea = ctx.window.document.getElementById('wp-scholar-bookmarklet-copy-data');
      assert.ok(textarea, 'copy panel is shown');
      assert.equal(JSON.parse(textarea.value).publications.length, 2);
    });
  });
}
