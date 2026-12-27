import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createWindow, readAsset } from './helpers.mjs';

const script = readAsset('assets/js/scholar-sorting.js');

/**
 * Markup shaped like Shortcode::render_publications() output.
 */
function profileMarkup(publications, pagination = { current_page: 1, total_pages: 1, page_arg: 'scholar_page' }) {
  const rows = publications.map((pub) => `
    <tr>
      <td class="publication-info"><a class="scholar-publication-title" href="#">${pub.title}</a></td>
      <td class="publication-year" data-year="${pub.year}">${pub.year}</td>
      <td class="publication-citations" data-citations="${pub.citations}">${pub.citations}</td>
    </tr>`).join('');

  return `
    <div class="scholar-profile" data-pagination='${JSON.stringify(pagination)}'>
      <div class="scholar-card-content">
        <table class="scholar-publications-table" data-sortable="true">
          <thead><tr>
            <th class="publication-title sortable" data-sort="title" tabindex="0"><span class="sort-arrow"></span></th>
            <th class="publication-year sortable" data-sort="year" tabindex="0"><span class="sort-arrow"></span></th>
            <th class="publication-citations sortable" data-sort="citations" tabindex="0"><span class="sort-arrow"></span></th>
          </tr></thead>
          <tbody class="publications-tbody">${rows}</tbody>
        </table>
      </div>
    </div>`;
}

const SAMPLE = [
  { title: 'Beta', year: 2019, citations: 10 },
  { title: 'alpha', year: 2021, citations: 5 },
  { title: 'Gamma', year: 2019, citations: 50 },
];

function load(html, url) {
  const window = createWindow(`<!DOCTYPE html><html><body>${html}</body></html>`, url);
  window.eval(script);
  return window;
}

function titles(table) {
  return [...table.querySelectorAll('.publications-tbody .scholar-publication-title')].map((a) => a.textContent);
}

function click(window, table, field) {
  table.querySelector(`th[data-sort="${field}"]`).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
}

test('sorts by year descending with citations as the tie-breaker', () => {
  const window = load(profileMarkup(SAMPLE));
  const table = window.document.querySelector('table');

  click(window, table, 'year');

  assert.deepEqual(titles(table), ['alpha', 'Gamma', 'Beta']);
  assert.ok(table.querySelector('th[data-sort="year"]').classList.contains('sorted-desc'));
});

test('clicking the same column again toggles to ascending', () => {
  const window = load(profileMarkup(SAMPLE));
  const table = window.document.querySelector('table');

  click(window, table, 'citations');
  click(window, table, 'citations');

  assert.deepEqual(titles(table), ['alpha', 'Beta', 'Gamma']);
  assert.equal(table.querySelector('th[data-sort="citations"] .sort-arrow').textContent, ' ↑');
});

test('title sort is case-insensitive', () => {
  const window = load(profileMarkup(SAMPLE));
  const table = window.document.querySelector('table');

  click(window, table, 'title');
  click(window, table, 'title');

  assert.deepEqual(titles(table), ['alpha', 'Beta', 'Gamma']);
});

test('Enter key sorts like a click', () => {
  const window = load(profileMarkup(SAMPLE));
  const table = window.document.querySelector('table');

  table.querySelector('th[data-sort="citations"]')
    .dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

  assert.deepEqual(titles(table), ['Gamma', 'Beta', 'alpha']);
});

test('two profiles on one page keep their own rows', () => {
  // Regression: rows were kept in one page-wide array, so sorting the first
  // table filled it with the second table's publications.
  const window = load(
    profileMarkup(SAMPLE) +
    profileMarkup([{ title: 'Other profile paper', year: 2000, citations: 1 }], { current_page: 1, total_pages: 1, page_arg: 'scholar_page_abc' })
  );
  const [first, second] = window.document.querySelectorAll('table');

  click(window, first, 'year');

  assert.deepEqual(titles(first), ['alpha', 'Gamma', 'Beta']);
  assert.deepEqual(titles(second), ['Other profile paper']);
});

test('sorting stores the sort in the URL and resets only this table\'s page', () => {
  const window = load(
    profileMarkup(SAMPLE, { current_page: 2, total_pages: 3, page_arg: 'scholar_page_abc' }),
    'https://example.com/pubs/?scholar_page_abc=2&scholar_page=4#list'
  );
  const table = window.document.querySelector('table');

  click(window, table, 'year');

  const url = new URL(window.location.href);
  assert.equal(url.searchParams.get('scholar_sort_by'), 'year');
  assert.equal(url.searchParams.get('scholar_sort_order'), 'desc');
  assert.equal(url.searchParams.has('scholar_page_abc'), false);
  assert.equal(url.searchParams.get('scholar_page'), '4');
  assert.equal(url.hash, '#list');
});

test('multi-page tables show a reload hint whose link is never parsed as HTML', () => {
  const window = load(
    profileMarkup(SAMPLE, { current_page: 1, total_pages: 3, page_arg: 'scholar_page' }),
    'https://example.com/pubs/?q="><img src=x onerror=alert(1)>'
  );
  const table = window.document.querySelector('table');

  click(window, table, 'year');
  click(window, table, 'title');

  const messages = window.document.querySelectorAll('.scholar-sort-message');
  assert.equal(messages.length, 1, 'a second sort replaces the previous hint');
  assert.equal(window.document.querySelectorAll('img').length, 0);
  assert.equal(messages[0].querySelector('a').href, window.location.href);
});

test('single-page tables show no reload hint', () => {
  const window = load(profileMarkup(SAMPLE));
  click(window, window.document.querySelector('table'), 'year');

  assert.equal(window.document.querySelector('.scholar-sort-message'), null);
});

test('a sort from the URL is shown on every table on load', () => {
  const window = load(
    profileMarkup(SAMPLE) + profileMarkup(SAMPLE),
    'https://example.com/pubs/?scholar_sort_by=citations&scholar_sort_order=asc'
  );

  for (const table of window.document.querySelectorAll('table')) {
    assert.ok(table.querySelector('th[data-sort="citations"]').classList.contains('sorted-asc'));
  }
});

test('an invalid sort field in the URL is ignored', () => {
  const window = load(profileMarkup(SAMPLE), 'https://example.com/pubs/?scholar_sort_by=bogus');

  assert.equal(window.document.querySelectorAll('.sorted-asc, .sorted-desc').length, 0);
});
