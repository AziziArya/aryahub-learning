import test from 'node:test';
import assert from 'node:assert/strict';
import { quickBody, dueFrom } from '../../public/assets/js/core/quick-add.js';

const NOW = Date.parse('2026-12-08T08:00:00Z');

test('nothing empty is sent', () => {
  for (const kind of ['task', 'goal', 'note']) { assert.equal(quickBody(kind, { title: '   ' }, NOW).error, 'title'); }
  assert.equal(quickBody('goal', { title: 'x', target: '' }, NOW).error, 'target');
  assert.equal(quickBody('goal', { title: 'x', target: '0' }, NOW).error, 'target');
  assert.equal(quickBody('task', { title: 'x', due: 'pick', date: '' }, NOW).error, 'date');
});

test('shortcuts mean the end of a Tehran day', () => {
  assert.equal(dueFrom('today', '', NOW), '2026-12-08T20:29:00.000Z');
  assert.equal(dueFrom('tomorrow', '', NOW), '2026-12-09T20:29:00.000Z');
  assert.equal(dueFrom('pick', '2027-01-02', NOW), '2027-01-02T20:29:00.000Z');
  assert.equal(dueFrom('', '', NOW), null);
});

test('each kind sends the fields of its own API', () => {
  assert.deepEqual(quickBody('task', { title: ' a ', priority: 'high', subjectId: 's' }, NOW).body, { title: 'a', priority: 'high', dueAt: null, plan: { subjectId: 's' } });
  assert.deepEqual(quickBody('goal', { title: 'b', target: '۱۲', unit: ' صفحه ' }, NOW).body, { title: 'b', targetValue: 12, unit: 'صفحه', endAt: null });
  assert.deepEqual(quickBody('note', { title: 'c', content: '' }, NOW).body, { title: 'c', content: '' });
});
