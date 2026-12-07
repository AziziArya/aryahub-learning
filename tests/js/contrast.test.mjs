// Contrast of the text/background pairs of both themes, computed from tokens.css (WCAG 2 relative luminance).
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const css = readFileSync(new URL('../../public/assets/css/tokens.css', import.meta.url), 'utf8');
const colours = (block) => Object.fromEntries([...block.matchAll(/--([a-z0-9-]+):\s*(#[0-9A-Fa-f]{6})/g)].map((m) => [m[1], m[2]]));
const blockAfter = (start) => { const from = css.indexOf('{', css.indexOf(start)); return css.slice(from, css.indexOf('}', from)); };
const light = colours(blockAfter(':root {'));
const dark = { ...light, ...colours(blockAfter(':root[data-theme="dark"]')) };
const auto = { ...light, ...colours(blockAfter(':root:not([data-theme="light"])')) };

const luminance = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
  .map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4))
  .reduce((sum, c, i) => sum + c * [0.2126, 0.7152, 0.0722][i], 0);
const ratio = (a, b) => { const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x); return (hi + 0.05) / (lo + 0.05); };

const PAIRS = [['ink', 'paper'], ['ink', 'leaf'], ['ink-2', 'paper'], ['ink-3', 'leaf'], ['ink-3', 'paper'], ['indigo', 'leaf'], ['indigo', 'indigo-soft'], ['on-brand', 'indigo'],
  ['sage-ink', 'sage-soft'], ['clay-ink', 'clay-soft'], ['saffron-ink', 'saffron-soft'], ['on-saffron', 'saffron'], ['on-surface-ink', 'surface-ink']];

test('both ways of getting the dark theme use the same colours', () => assert.deepEqual(auto, dark));

for (const [name, theme] of [['light', light], ['dark', dark]]) {
  test(`${name} theme: body text pairs reach 4.5:1`, () => {
    for (const [fg, bg] of PAIRS) {
      assert.ok(theme[fg] && theme[bg], `${fg}/${bg} defined`);
      assert.ok(ratio(theme[fg], theme[bg]) >= 4.5, `${name} ${fg} on ${bg}: ${ratio(theme[fg], theme[bg]).toFixed(2)}`);
    }
    console.log(`# ${name} lowest ratio: ${Math.min(...PAIRS.map(([f, b]) => ratio(theme[f], theme[b]))).toFixed(2)}`);
  });
}
