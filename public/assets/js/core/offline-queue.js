// Tasks and notes written while offline wait here, per account, until they can be sent. Nothing else is queued.
// Conflict rule: an edit carries the "updatedAt" it was made from. If the stored item changed (or was deleted) since then,
// nothing is overwritten: the offline text is saved as a new copy. Ticking a task done/undone has no text to lose and just applies.

const CREATABLE = { task: ['title', 'description', 'priority', 'dueAt', 'plan'], note: ['title', 'content', 'subjectId'] };
const METHODS = { task: ['createTask', 'updateTask'], note: ['createNote', 'updateNote'] };
export const queueKey = (userId) => `aryahub.queue.${userId}`;

/** @param {{storage: Storage, userId: string, api: object, copySuffix: string, now?: () => number}} deps */
export function createQueue({ storage, userId, api, copySuffix, now = Date.now }) {
  const key = queueKey(userId);
  let counter = 0;
  let running = null;

  const read = () => { try { const list = JSON.parse(storage.getItem(key) ?? '[]'); return Array.isArray(list) ? list : []; } catch { return []; } };
  const write = (list) => { if (list.length) { storage.setItem(key, JSON.stringify(list)); } else { storage.removeItem(key); } };
  const change = (id, fn) => write(read().flatMap((item) => (item.id === id ? fn(item) : [item])));

  /** Throws when the device cannot store it (full or blocked storage): the caller then reports the network error. */
  function add({ kind, targetId = null, body, base = null }) {
    const list = read();
    const same = targetId && list.find((item) => item.kind === kind && item.targetId === targetId);
    if (same) {
      const plan = same.body.plan || body.plan ? { plan: { ...same.body.plan, ...body.plan } } : {};
      same.body = { ...same.body, ...body, ...plan }; same.base ??= base; same.rev += 1; same.error = null;
    } else {
      list.push({ id: `${now().toString(36)}-${(counter += 1)}-${Math.floor(Math.random() * 1e9).toString(36)}`, kind, targetId, body, base, rev: 0, error: null });
    }
    write(list);
  }

  const copyOf = (item) => {
    const body = Object.fromEntries(CREATABLE[item.kind].filter((k) => item.body[k] !== undefined && item.body[k] !== null).map((k) => [k, item.body[k]]));
    body.title = `${String(body.title).slice(0, 200 - copySuffix.length)}${copySuffix}`;
    return body;
  };

  async function send(item) {
    const [create, update] = METHODS[item.kind];
    if (!item.targetId) { await api[create](item.body); return 'sent'; }
    try {
      await api[update](item.targetId, item.base ? { ...item.body, ifUpdatedAt: item.base } : item.body);
      return 'sent';
    } catch (error) {
      if (error?.code !== 'EDIT_CONFLICT' && error?.status !== 404) { throw error; }
      if (item.body.title === undefined) { return 'dropped'; }   // only a status tick for something that is gone
      await api[create](copyOf(item));
      return 'copied';
    }
  }

  async function run() {
    const result = { sent: 0, copied: 0, failed: 0 };
    for (const item of read()) {
      if (item.error) { continue; }
      try {
        const outcome = await send(item);
        if (outcome === 'sent') { result.sent += 1; } else if (outcome === 'copied') { result.copied += 1; }
        // Edited again while it was on the way: keep the newer text and send it next time, without the old "updatedAt".
        change(item.id, (stored) => (stored.rev === item.rev ? [] : [{ ...stored, base: null }]));
      } catch (error) {
        const status = error?.status ?? 0;
        if (status === 0 || status === 401 || status === 403 || status === 429 || status >= 500) { break; }   // try again later
        result.failed += 1;
        change(item.id, (stored) => [{ ...stored, error: error?.code ?? 'GENERIC' }]);   // refused for good: never retried silently
      }
    }
    return result;
  }

  return {
    add,
    items: read,
    pending: () => read().filter((item) => !item.error).length,
    failed: () => read().filter((item) => item.error).length,
    discardFailed: () => write(read().filter((item) => !item.error)),
    clear: () => write([]),
    flush: () => { running ??= run().finally(() => { running = null; }); return running; },
  };
}
