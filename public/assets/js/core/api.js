// The only place that calls fetch. Same-origin, cookie session (HttpOnly, so scripts never see it), JSON in and out.
import { ApiError } from './errors.js';
import { withBase } from './base.js';

let onUnauthorized = () => {};
export function setUnauthorizedHandler(fn) { onUnauthorized = fn; }

// Callers pass app paths ('/api/...'); the install prefix ('/learning') is added here and nowhere else.
export function buildUrl(appPath, query) {
  const path = withBase(appPath);
  if (!query) { return path; }
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) { if (value !== null && value !== undefined && value !== '') { params.set(key, String(value)); } }
  const text = params.toString();
  return text === '' ? path : `${path}?${text}`;
}

async function readBody(response) {
  if (response.status === 204) { return null; }
  const text = await response.text();
  if (text === '') { return null; }
  try { return JSON.parse(text); } catch { return null; }
}

export async function request(method, path, { query, body, signal } = {}) {
  const headers = { Accept: 'application/json' };
  const init = { method, headers, credentials: 'same-origin', signal };
  if (method !== 'GET') {
    headers['Content-Type'] = 'application/json';
    init.body = JSON.stringify(body ?? {});   // the server only accepts JSON bodies for unsafe methods
  }
  let response;
  try {
    response = await fetch(buildUrl(path, query), init);
  } catch (cause) {
    if (cause?.name === 'AbortError') { throw cause; }
    throw new ApiError({ status: 0, code: 'NETWORK' });
  }
  const data = await readBody(response);
  if (response.ok) { return data; }
  const e = data?.error ?? {};
  const error = new ApiError({ status: response.status, code: e.code ?? (response.status >= 500 ? 'INTERNAL' : 'GENERIC'), message: e.message ?? '', details: e.details ?? null,
    requestId: e.requestId ?? null, retryAfter: Number(response.headers.get('Retry-After')) || null });
  if (response.status === 401) { onUnauthorized(path, error); }
  throw error;
}

export const api = {
  get: (path, options) => request('GET', path, options),
  post: (path, body, options) => request('POST', path, { ...options, body }),
  put: (path, body, options) => request('PUT', path, { ...options, body }),
  patch: (path, body, options) => request('PATCH', path, { ...options, body }),
  delete: (path, options) => request('DELETE', path, options),
};
