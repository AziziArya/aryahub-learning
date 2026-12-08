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
  throw failure(response, data, path);
}

function failure(response, data, path) {
  const e = data?.error ?? {};
  const error = new ApiError({ status: response.status, code: e.code ?? (response.status >= 500 ? 'INTERNAL' : 'GENERIC'), message: e.message ?? '', details: e.details ?? null,
    requestId: e.requestId ?? null, retryAfter: Number(response.headers.get('Retry-After')) || null });
  if (response.status === 401) { onUnauthorized(path, error); }
  return error;
}

/** GET a file (CSV/JSON export). Resolves to { blob, filename }; failures are the same ApiError as request(). */
export async function download(path, { query, signal } = {}) {
  let response;
  try {
    response = await fetch(buildUrl(path, query), { method: 'GET', headers: { Accept: '*/*' }, credentials: 'same-origin', signal });
  } catch (cause) {
    if (cause?.name === 'AbortError') { throw cause; }
    throw new ApiError({ status: 0, code: 'NETWORK' });
  }
  if (!response.ok) { throw failure(response, await readBody(response), path); }
  const match = /filename="([A-Za-z0-9._-]+)"/.exec(response.headers.get('Content-Disposition') ?? '');
  let blob;
  try { blob = await response.blob(); } catch { throw new ApiError({ status: 0, code: 'NETWORK' }); }
  return { blob, filename: match ? match[1] : 'export' };
}

export const api = {
  get: (path, options) => request('GET', path, options),
  post: (path, body, options) => request('POST', path, { ...options, body }),
  put: (path, body, options) => request('PUT', path, { ...options, body }),
  patch: (path, body, options) => request('PATCH', path, { ...options, body }),
  delete: (path, options) => request('DELETE', path, options),
};

/** Multipart upload of one file with progress (fetch cannot report it). The custom header cannot be sent by a cross-site form. */
export function upload(path, { query, file, onProgress } = {}) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', buildUrl(path, query));
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-AryaHub-Upload', '1');
    xhr.upload.onprogress = (e) => { if (e.lengthComputable) { onProgress?.(e.loaded / e.total); } };
    xhr.onerror = () => reject(new ApiError({ status: 0, code: 'NETWORK' }));
    xhr.onload = () => {
      let data = null;
      try { data = JSON.parse(xhr.responseText); } catch { data = null; }
      if (xhr.status >= 200 && xhr.status < 300) { resolve(data); return; }
      reject(failure({ status: xhr.status, headers: { get: (n) => xhr.getResponseHeader(n) } }, data ?? (xhr.status === 413 ? { error: { code: 'FILE_TOO_LARGE' } } : null), path));
    };
    const form = new FormData();
    form.append('file', file);
    xhr.send(form);
  });
}
