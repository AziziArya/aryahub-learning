import test from 'node:test';
import assert from 'node:assert/strict';
import { weekDays, monthDays, dayLoad } from '../../public/assets/js/core/planner.js';
import { jalaliParts } from '../../public/assets/js/core/format.js';

test('a week starts on Saturday', () => {
  const days = weekDays('2026-12-07'); // a Monday
  assert.equal(days.length, 7);
  assert.equal(days[0], '2026-12-05');
  assert.equal(days[6], '2026-12-11');
  assert.equal(weekDays('2026-12-05')[0], '2026-12-05');
});

test('a month is a Jalali month', () => {
  const { days, lead } = monthDays('2026-12-07'); // Azar 1405
  assert.equal(days.length, 30);
  assert.equal(days[0], '2026-11-22');
  assert.equal(jalaliParts(Date.parse(`${days[0]}T12:00:00Z`)).day, 1);
  assert.equal(lead, 1); // that day is a Sunday
});

test('only open tasks count against the day', () => {
  const t = (status, estimateMinutes) => ({ status, plan: { estimateMinutes } });
  assert.deepEqual(dayLoad([t('pending', 90), t('completed', 60), t('in_progress', 45), t('pending', null)], 120), { planned: 135, available: 120, over: 15 });
});
