// Hash routing: the server only ever sees "/", so refresh and deep links always work and no server routes are needed.
export function parseHash(hash) {
  const raw = String(hash ?? '').replace(/^#/, '');
  const [pathPart, queryPart = ''] = raw.split('?');
  let path = pathPart.startsWith('/') ? pathPart : `/${pathPart}`;
  path = path.replace(/\/+$/, '') || '/';
  return { path, query: Object.fromEntries(new URLSearchParams(queryPart)) };
}

export function matchRoute(routes, path) {
  for (const route of routes) {
    const names = [];
    const pattern = route.path.replace(/:([A-Za-z]+)/g, (_, name) => { names.push(name); return '([^/]+)'; });
    const m = new RegExp(`^${pattern}$`).exec(path);
    if (m) { return { route, params: Object.fromEntries(names.map((n, i) => [n, decodeURIComponent(m[i + 1])])) }; }
  }
  return null;
}

/** Only same-app paths are accepted as a "return here after sign-in" target. */
export function safeNext(next) { return typeof next === 'string' && /^\/[A-Za-z0-9/_-]*$/.test(next) ? next : '/'; }

export function hrefFor(path, query) {
  const q = new URLSearchParams(query ?? {}).toString();
  return `#${path}${q === '' ? '' : `?${q}`}`;
}

export function createRouter(onChange) {
  const run = () => onChange(parseHash(window.location.hash));
  return {
    start() { window.addEventListener('hashchange', run); run(); },
    go(path, query) { const next = hrefFor(path, query); if (window.location.hash === next) { run(); } else { window.location.hash = next; } },
    replace(path, query) { window.history.replaceState(null, '', `/${hrefFor(path, query)}`); run(); },
  };
}
