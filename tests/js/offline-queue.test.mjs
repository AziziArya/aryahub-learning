// node --test tests/js/*.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { createQueue, queueKey } from '../../public/assets/js/core/offline-queue.js';

const memory = () => { const map = new Map(); return { getItem: (k) => map.get(k) ?? null, setItem: (k, v) => map.set(k, String(v)), removeItem: (k) => map.delete(k), map }; };
const fail = (status, code) => Object.assign(new Error(code), { status, code });
const fake = (behaviour = {}) => {
  const calls = [];
  const api = Object.fromEntries(['createTask', 'updateTask', 'createNote', 'updateNote'].map((name) => [name, async (...args) => { calls.push([name, ...args]); await behaviour[name]?.(...args); }]));
  return { api, calls };
};
const make = (behaviour, storage = memory()) => { const f = fake(behaviour); return { ...f, storage, queue: createQueue({ storage, userId: 'u1', api: f.api, copySuffix: ' (copy)' }) }; };

test('creates are sent in order and removed', async () => {
  const { queue, calls, storage } = make();
  queue.add({ kind: 'task', body: { title: 'a' } });
  queue.add({ kind: 'note', body: { title: 'b', content: 'x' } });
  assert.equal(queue.pending(), 2);
  assert.deepEqual(await queue.flush(), { sent: 2, copied: 0, failed: 0 });
  assert.deepEqual(calls.map((c) => c[0]), ['createTask', 'createNote']);
  assert.equal(storage.map.has(queueKey('u1')), false);
});

test('two edits of one item become one request that keeps the first base', async () => {
  const { queue, calls } = make();
  queue.add({ kind: 'note', targetId: 'n1', body: { title: 'one' }, base: 't1' });
  queue.add({ kind: 'note', targetId: 'n1', body: { title: 'two' }, base: 't9' });
  await queue.flush();
  assert.deepEqual(calls, [['updateNote', 'n1', { title: 'two', ifUpdatedAt: 't1' }]]);
});

test('a conflict never overwrites: the offline text becomes a copy', async () => {
  const { queue, calls } = make({ updateTask: () => { throw fail(409, 'EDIT_CONFLICT'); } });
  queue.add({ kind: 'task', targetId: 't1', body: { title: 'x'.repeat(200), description: null, priority: 'high', dueAt: null, status: 'pending' }, base: 'old' });
  assert.deepEqual(await queue.flush(), { sent: 0, copied: 1, failed: 0 });
  assert.equal(calls[1][0], 'createTask');
  assert.deepEqual(Object.keys(calls[1][1]).sort(), ['priority', 'title']);
  assert.equal(calls[1][1].title.length, 200);
  assert.ok(calls[1][1].title.endsWith(' (copy)'));
});

test('a tick on a deleted task is dropped', async () => {
  const { queue, calls } = make({ updateTask: () => { throw fail(404, 'NOT_FOUND'); } });
  queue.add({ kind: 'task', targetId: 't1', body: { status: 'completed' } });
  await queue.flush();
  assert.equal(calls.length, 1);
  assert.equal(queue.items().length, 0);
});

test('no connection, a lost session or a server error keep everything for later', async () => {
  for (const status of [0, 401, 429, 500]) {
    const { queue, calls } = make({ createTask: () => { throw fail(status, 'X'); } });
    queue.add({ kind: 'task', body: { title: 'a' } });
    queue.add({ kind: 'task', body: { title: 'b' } });
    await queue.flush();
    assert.equal(calls.length, 1, `status ${status} stops the run`);
    assert.equal(queue.pending(), 2);
  }
});

test('a refused item is kept, reported, not retried, and does not block the rest', async () => {
  const { queue, calls } = make({ createTask: (body) => { if (body.title === 'bad') { throw fail(422, 'VALIDATION_FAILED'); } } });
  queue.add({ kind: 'task', body: { title: 'bad' } });
  queue.add({ kind: 'task', body: { title: 'good' } });
  assert.deepEqual(await queue.flush(), { sent: 1, copied: 0, failed: 1 });
  await queue.flush();
  assert.equal(calls.length, 2);
  assert.equal(queue.failed(), 1);
  queue.discardFailed();
  assert.equal(queue.items().length, 0);
});

test('an edit made while sending is not lost', async () => {
  let queue;
  const made = make({ updateNote: () => { if (made.calls.length === 1) { queue.add({ kind: 'note', targetId: 'n1', body: { content: 'newer' } }); } } });
  queue = made.queue;
  queue.add({ kind: 'note', targetId: 'n1', body: { content: 'older' }, base: 't1' });
  await queue.flush();
  assert.equal(queue.pending(), 1);
  await queue.flush();
  assert.deepEqual(made.calls[1], ['updateNote', 'n1', { content: 'newer' }]);
});

test('accounts do not see each other and damaged storage is ignored', () => {
  const storage = memory();
  const a = createQueue({ storage, userId: 'a', api: {}, copySuffix: '' });
  const b = createQueue({ storage, userId: 'b', api: {}, copySuffix: '' });
  a.add({ kind: 'task', body: { title: 'mine' } });
  assert.equal(b.items().length, 0);
  storage.setItem(queueKey('b'), '{not json');
  assert.deepEqual(b.items(), []);
});
