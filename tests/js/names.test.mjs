import test from 'node:test';
import assert from 'node:assert/strict';
import { nameKey, suggest } from '../../public/assets/js/core/names.js';

test('spellings of one name', () => {
  assert.equal(nameKey('  زیست‌شناسي '), nameKey('زیست شناسی'));
  assert.equal(nameKey('كامپیوتر'), nameKey('کامپیوتر'));
  assert.notEqual(nameKey('ریاضی'), nameKey('ریاضی ۲'));
});

test('suggestions and the offer to create', () => {
  const rows = [{ name: 'ریاضی ۲' }, { name: 'ریاضی' }, { name: 'علوم' }];
  assert.deepEqual(suggest(rows, 'ریاضي').matches.map((r) => r.name), ['ریاضی', 'ریاضی ۲']);
  assert.equal(suggest(rows, 'ریاضي').isNew, false);
  assert.equal(suggest(rows, 'هنر').isNew, true);
  assert.equal(suggest(rows, '').isNew, false);
  assert.equal(suggest(rows, '').matches.length, 3);
});
