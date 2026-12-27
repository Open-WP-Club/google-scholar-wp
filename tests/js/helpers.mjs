import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

export const root = fileURLToPath(new URL('../../', import.meta.url));

export function readAsset(path) {
  return readFileSync(root + path, 'utf8');
}

export function readFixture(name) {
  return readFileSync(`${root}tests/Fixtures/${name}`, 'utf8');
}

/**
 * A jsdom window with the given markup, ready for window.eval().
 */
export function createWindow(html, url = 'https://example.com/publications/') {
  return new JSDOM(html, { url, runScripts: 'outside-only', pretendToBeVisual: true }).window;
}

/**
 * Resolve once check() returns a truthy value (polls the event loop, for
 * promise chains inside scripts we can't await directly).
 */
export async function waitFor(check, timeoutMs = 2000) {
  const started = Date.now();
  for (;;) {
    const value = check();
    if (value) {
      return value;
    }
    if (Date.now() - started > timeoutMs) {
      throw new Error('waitFor timed out');
    }
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
}

/**
 * Turn a bookmarklet source into what Settings::build_bookmarklet_href()
 * produces before URL-encoding: leading doc comment stripped, settings
 * baked into the placeholders.
 */
export function prepareBookmarklet(source, { maxPublications = 200, expandAuthors = false } = {}) {
  return source
    .replace(/^\/\*\*[\s\S]*?\*\/\s*/, '')
    .replace(/\n\s*\n/g, '\n')
    .replaceAll('__MAX_PUBLICATIONS__', String(maxPublications))
    .replaceAll('__EXPAND_AUTHORS__', expandAuthors ? 'true' : 'false');
}
