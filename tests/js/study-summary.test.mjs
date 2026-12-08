import test from 'node:test';
import assert from 'node:assert/strict';
import { startSummary, soundSummary } from '../../public/assets/js/core/study-summary.js';
import { fa } from '../../public/assets/js/core/fa.js';

const T = fa.study;
const number = (n) => String(n);

test('closed buttons say what is chosen, never null or undefined', () => {
  assert.equal(soundSummary({}, T, number), T.silent);
  assert.equal(soundSummary(undefined, T, number), T.silent);
  assert.equal(soundSummary({ fire: 20, rain: 60, wind: 0 }, T, number), 'باران 60٪ · آتش 20٪');
  assert.equal(soundSummary({ fire: 20, rain: 60, wind: 5 }, T, number), 'باران 60٪ · آتش 20٪ +1');
  assert.equal(startSummary({ rhythm: 'pomodoro', focusMinutes: 40 }, T, number), 'پومودورو · 25 دقیقه');
  assert.equal(startSummary({ rhythm: 'custom', focusMinutes: 40 }, T, number), 'دلخواه · 40 دقیقه');
  for (const rhythm of ['pomodoro', 'deep', 'custom']) { assert.doesNotMatch(startSummary({ rhythm, focusMinutes: 30 }, T, number), /null|undefined/); }
});
