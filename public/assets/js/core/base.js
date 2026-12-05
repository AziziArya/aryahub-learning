// The URL prefix the app is installed under ('' at the domain root, '/learning' in a sub-folder).
// The server writes it into <meta name="app-base"> (no inline script: the CSP forbids it). Anything odd falls back to ''.
function readBase() {
  const raw = document.querySelector('meta[name="app-base"]')?.getAttribute('content') ?? '';
  return /^(\/[A-Za-z0-9._~-]+)*$/.test(raw) && !/\/\.\.?(\/|$)/.test(raw) ? raw : '';
}

export const BASE = readBase();

/** Prefixes a same-site absolute path ('/api/x') with the install base. Other values are returned unchanged. */
export function withBase(path) {
  return typeof path === 'string' && path.startsWith('/') && !path.startsWith('//') ? `${BASE}${path}` : path;
}
