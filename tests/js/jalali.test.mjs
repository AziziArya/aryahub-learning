import test from 'node:test';
import assert from 'node:assert/strict';
import { parseDay, isoFrom, dayText, timeText } from '../../public/assets/js/core/jalali.js';

test('Jalali and Gregorian days', () => {
  assert.deepEqual(parseDay('1405/09/20'), { year: 2026, month: 12, day: 11 });
  assert.deepEqual(parseDay('۱۴۰۴/۱/۱'), { year: 2025, month: 3, day: 21 });
  assert.deepEqual(parseDay('1403/12/30'), { year: 2025, month: 3, day: 20 });
  assert.deepEqual(parseDay('2026-12-11'), { year: 2026, month: 12, day: 11 });
  for (const bad of ['1404/12/30', '2026-02-30', '1405/13/01', 'فردا', '']) { assert.equal(parseDay(bad), null, bad); }
});

test('Tehran wall clock round trip', () => {
  const iso = isoFrom('1405/09/20', '', '23:59');
  assert.equal(iso, '2026-12-11T20:29:00.000Z');
  assert.equal(dayText(iso), '1405/09/20');
  assert.equal(timeText(iso), '23:59');
  assert.equal(isoFrom('1405/09/20', '25:00'), null);
});
