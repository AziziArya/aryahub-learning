// Connects the offline queue to the signed-in account: saving that survives a lost connection, and sending when it returns.
import { auth } from './auth.js';
import { createStore } from './store.js';
import { createQueue } from './offline-queue.js';
import { workspaceApi } from '../api/workspace.js';
import { fa } from './fa.js';

export const sync = createStore({ pending: 0, failed: 0, copied: 0 });
const queues = new Map();

function queue() {
  const user = auth.get().status === 'authenticated' ? auth.get().user : null;
  if (!user?.id) { return null; }
  if (!queues.has(user.id)) { queues.set(user.id, createQueue({ storage: window.localStorage, userId: user.id, api: workspaceApi, copySuffix: fa.offline.copySuffix })); }
  return queues.get(user.id);
}

const publish = (copied = sync.get().copied) => { const q = queue(); sync.set({ pending: q?.pending() ?? 0, failed: q?.failed() ?? 0, copied }); };

export async function flushQueue() {
  const q = queue();
  if (!q || auth.get().user.mustChangePassword || navigator.onLine === false || q.pending() === 0) { publish(); return; }
  const send = async () => { const result = await q.flush(); publish(result.copied); };
  // Two open tabs must not send the same item twice.
  if (navigator.locks) { await navigator.locks.request('aryahub-sync', send); } else { await send(); }
}

/** Sends a create or edit of a task or note; if there is no connection it is kept on this device. @returns {Promise<{queued: boolean}>} */
export async function saveOrQueue({ kind, targetId = null, body, base = null }) {
  const method = `${targetId ? 'update' : 'create'}${kind === 'task' ? 'Task' : 'Note'}`;
  try {
    await (targetId ? workspaceApi[method](targetId, body) : workspaceApi[method](body));
    return { queued: false };
  } catch (error) {
    const q = queue();
    if (error?.code !== 'NETWORK' || !q) { throw error; }
    try { q.add({ kind, targetId, body, base }); } catch { throw error; }
    publish();
    return { queued: true };
  }
}

export const discardFailed = () => { queue()?.discardFailed(); publish(); };
export const unsentCount = () => { const q = queue(); return q ? q.items().length : 0; };
export const clearQueue = () => { queue()?.clear(); publish(0); };

export function startSync() {
  window.addEventListener('online', () => { flushQueue(); });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { flushQueue(); } });
  auth.subscribe(() => { publish(0); flushQueue(); });
  flushQueue();
}
