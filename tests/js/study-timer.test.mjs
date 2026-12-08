import test from 'node:test';
import assert from 'node:assert/strict';
import { remainingAt, breakRemaining, breakFor, pieces, progressOf, handAngles } from '../../public/assets/js/core/study-timer.js';

test('time comes from the start point, not from ticks', () => {
  const running = { remainingSeconds: 1500, status: 'active', at: 1000000 };
  assert.equal(remainingAt(running, 1000000), 1500);
  assert.equal(remainingAt(running, 1000000 + 600000), 900);   // ten minutes in a sleeping tab
  assert.equal(remainingAt(running, 1000000 + 9999999), 0);
  assert.equal(remainingAt({ ...running, status: 'paused' }, 1000000 + 600000), 1500);
  assert.equal(breakRemaining({ endsAt: 60000 }, 1000), 59);
  assert.equal(progressOf(750, 1500), 0.5);
});

test('rest suggestions', () => {
  assert.equal(breakFor('pomodoro', 1), 5);
  assert.equal(breakFor('pomodoro', 4), 15);
  assert.equal(breakFor('deep', 3), 10);
  assert.equal(breakFor('custom', 2, 7), 7);
});

test('what a countdown shows', () => {
  assert.deepEqual(pieces(1500, true), [25, 0]);
  assert.deepEqual(pieces(3725, true), [1, 2, 5]);
  assert.deepEqual(pieces(59, false), [1]);
  assert.deepEqual(pieces(3600, false), [1, 0]);
  assert.deepEqual(handAngles(15, 30, 0), { hour: 105, minute: 180, second: 0 });
});
