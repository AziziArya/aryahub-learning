import test from 'node:test';
import assert from 'node:assert/strict';
import { lockedAt, heatLevel, heatWeeks } from '../../public/assets/js/core/study-progress.js';

test('a look is locked until its level', () => {
  const locks = { scene: { city: 5 } };
  assert.equal(lockedAt(locks, 'scene', 'city', 4), 5);
  assert.equal(lockedAt(locks, 'scene', 'city', 5), 0);
  assert.equal(lockedAt(locks, 'scene', 'rain', 1), 0);
  assert.equal(lockedAt(locks, 'face', 'ring', 1), 0);
});

test('five shades by minutes', () => {
  assert.deepEqual([0, 1, 25, 60, 120].map(heatLevel), [0, 1, 2, 3, 4]);
});

test('weeks run newest first and stop at today', () => {
  const weeks = heatWeeks({ from: '2026-11-28', to: '2026-12-06', minutes: { '2026-12-05': 30 } });
  assert.equal(weeks.length, 2);
  assert.equal(weeks[0].start, '2026-12-05');
  assert.equal(weeks[0].days[0].minutes, 30);
  assert.equal(weeks[0].days[2], null);
  assert.equal(weeks[1].days[6].date, '2026-12-04');
});
