// Run with: node --test tests/js/
import test from 'node:test';
import assert from 'node:assert/strict';
import * as f from '../../public/assets/js/core/format.js';

const plain = (s) => s.replace(/[\u2067\u2069\u200e\u200f]/g, '');

test('dates are Jalali, in Tehran time, in reading order', () => {
  assert.equal(plain(f.formatDate('2026-12-07T12:00:00Z')), '۱۶ آذر ۱۴۰۵');
  assert.equal(plain(f.formatDateTime('2026-12-07T12:23:00Z')), '۱۶ آذر ۱۴۰۵، ساعت ۱۵:۵۳');
  assert.equal(plain(f.formatDate('2026-12-07T21:00:00Z')), '۱۷ آذر ۱۴۰۵', 'after 20:30 UTC it is already tomorrow in Tehran');
  assert.ok(f.formatDateTime('2026-12-07T12:00:00Z').startsWith('\u2067'));
  assert.equal(f.formatDate('nonsense'), '');
});

test('day keys and datetime-local values use the Tehran clock', () => {
  assert.equal(f.dayKey('2026-12-07T20:29:00Z'), '2026-12-07');
  assert.equal(f.dayKey('2026-12-07T20:30:00Z'), '2026-12-08');
  assert.equal(f.toLocalInput('2026-12-07T12:23:00Z'), '2026-12-07T15:53');
  assert.equal(f.fromLocalInput('2026-12-07T15:53'), '2026-12-07T12:23:00.000Z');
  assert.equal(f.fromLocalInput(''), null);
  assert.equal(f.dayStart('2026-12-07'), Date.parse('2026-12-06T20:30:00Z'));
  assert.equal(f.addDays('2026-12-31', 1), '2027-01-01');
  assert.deepEqual(f.jalaliParts('2026-12-07T12:00:00Z'), { year: 1405, month: 9, day: 16 });
});

test('relative words count Tehran calendar days', () => {
  const now = Date.parse('2026-12-07T20:00:00Z');   // 23:30 in Tehran
  assert.equal(f.relativeDays('2026-12-07T21:00:00Z', now), 'فردا');
  assert.equal(f.relativeDays('2026-12-04T12:00:00Z', now), '۳ روز پیش');
  assert.equal(f.relativeTime('2026-12-07T19:55:00Z', now), '۵ دقیقه پیش');
});
