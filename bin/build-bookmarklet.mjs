/**
 * Build assets/js/scholar-bookmarklet.min.js from the readable source.
 *
 *   npm run build         write the minified file
 *   npm run build:check   fail if the committed file is out of date (CI)
 *
 * Settings::build_bookmarklet_href() turns the minified file into the
 * javascript: link, replacing __MAX_PUBLICATIONS__ / __EXPAND_AUTHORS__.
 * They are free identifiers, which terser never renames, so they survive.
 */
import { readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { minify } from 'terser';

const root = fileURLToPath(new URL('..', import.meta.url));
const sourcePath = `${root}assets/js/scholar-bookmarklet.js`;
const outputPath = `${root}assets/js/scholar-bookmarklet.min.js`;
const PLACEHOLDERS = ['__MAX_PUBLICATIONS__', '__EXPAND_AUTHORS__'];

export async function buildBookmarklet() {
  const source = await readFile(sourcePath, 'utf8');
  const { code } = await minify(source, {
    ecma: 2015,
    compress: { passes: 2 },
    mangle: true,
    format: { comments: false },
  });

  for (const placeholder of PLACEHOLDERS) {
    if (!code.includes(placeholder)) {
      throw new Error(`Minified bookmarklet lost the ${placeholder} placeholder`);
    }
  }

  return code;
}

async function main() {
  const code = await buildBookmarklet();

  if (process.argv.includes('--check')) {
    const committed = await readFile(outputPath, 'utf8').catch(() => '');
    if (committed !== code) {
      console.error('assets/js/scholar-bookmarklet.min.js is out of date - run `npm run build`.');
      process.exit(1);
    }
    console.log('scholar-bookmarklet.min.js is up to date.');
    return;
  }

  await writeFile(outputPath, code);
  console.log(`Wrote assets/js/scholar-bookmarklet.min.js (${code.length} bytes)`);
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  await main();
}
