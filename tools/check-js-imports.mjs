// Loads every page module that main.js can import, in Node, with a minimal DOM stub, and fails on any load-time error.
// Why: `export const title = fa.quiz.title` throws while the module loads when fa.quiz does not exist (0.3.5: five blank quiz pages),
// and a syntax check cannot see that. This is NOT a behavioural browser test: nothing is rendered or clicked.
// Usage: node tools/check-js-imports.mjs [dir-with-main.js]   (default: public/assets/js). Exit code 1 when a module fails to load.
import { readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const root = resolve(process.argv[2] ?? 'public/assets/js');

// Every property read, call or construction on the stub answers with another stub, so top-level code that touches the DOM, storage or location does not throw.
const stub = () => new Proxy(function () {}, {
  get: (_t, key) => (key === Symbol.toPrimitive ? () => '' : key === 'length' ? 0 : stub()),
  apply: () => stub(),
  construct: () => stub(),
  set: () => true,
});
globalThis.window = globalThis;
globalThis.document = stub();
globalThis.location = { hash: '', pathname: '/', search: '', href: '', origin: 'http://localhost' };
globalThis.history = stub();
globalThis.localStorage = stub();
globalThis.sessionStorage = stub();
globalThis.addEventListener = () => {};
Object.defineProperty(globalThis, 'navigator', { value: { language: 'fa', onLine: true, userAgent: 'node' }, configurable: true });

const main = readFileSync(join(root, 'main.js'), 'utf8');
const found = [...main.matchAll(/import\('(\.\/[^']+\.js)'\)/g)].map((m) => m[1]);
const modules = [...new Set(found)];
if (modules.length < 20) { console.error(`only ${modules.length} lazy imports found in main.js: the pattern in this script no longer matches`); process.exit(1); }

let failed = 0;
for (const rel of modules) {
  try {
    const m = await import(pathToFileURL(join(root, rel)).href);
    if (rel.startsWith('./pages/') && !rel.endsWith('/errors.js') && typeof m.render !== 'function') { failed++; console.error(`FAIL ${rel}: a page module must export render()`); continue; }
    if (rel.startsWith('./pages/') && !rel.endsWith('/errors.js') && typeof m.title !== 'string') { failed++; console.error(`FAIL ${rel}: a page module must export a title string`); continue; }
  } catch (error) {
    failed++;
    console.error(`FAIL ${rel}: ${String(error?.message ?? error).slice(0, 160)}`);
  }
}
console.log(`${modules.length} modules imported, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
