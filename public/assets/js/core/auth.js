// Who is signed in. The session itself is an HttpOnly cookie managed by the server; here we only mirror `GET /api/auth/me`.
// Route guards built on this are for convenience only: the server is the real security boundary.
import { api } from './api.js';
import { createStore } from './store.js';

export const auth = createStore({ status: 'unknown', user: null });

/** Throws on anything except "not signed in" (401), so the caller can offer a retry when the network is down.
 *  Resolves to the 401 code (e.g. SESSION_REPLACED) so the caller can say why nobody is signed in. */
export async function loadMe() {
  try {
    const { user } = await api.get('/api/auth/me');
    auth.set({ status: 'authenticated', user });
  } catch (error) {
    if (error?.status === 401) { auth.set({ status: 'anonymous', user: null }); return error.code; }
    throw error;
  }
}

export async function login(email, password) { await api.post('/api/auth/login', { email, password }); await loadMe(); }

export async function register(fields) { await api.post('/api/auth/register', fields); await loadMe(); }

export async function logout() {
  try { await api.post('/api/auth/logout', {}); } finally { auth.set({ status: 'anonymous', user: null }); }
}

export const isAdmin = () => auth.get().user?.role === 'admin';
export function markExpired() { auth.set({ status: 'anonymous', user: null }); }
