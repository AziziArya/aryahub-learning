// Service worker. It keeps only static files and the offline page. It never answers API requests and never stores a page
// that belongs to a session, so signing out leaves nothing behind in the cache.
const RELEASE = '0.9.0';   // must equal Version::APP (tests/PwaTest.php): a new release gets a new cache and drops the old ones
const PREFIX = 'aryahub-static-';
const CACHE = `${PREFIX}${RELEASE}`;
const SCOPE = new URL('./', self.location.href).pathname;
const PRECACHE = [
  'offline.html',
  `assets/css/fonts.css?v=${RELEASE}`,
  `assets/css/tokens.css?v=${RELEASE}`,
  `assets/css/base.css?v=${RELEASE}`,
  `assets/css/layout.css?v=${RELEASE}`,
  `assets/css/components.css?v=${RELEASE}`,
  `assets/css/study.css?v=${RELEASE}`,
  'assets/fonts/Vazirmatn-Variable.woff2',
  'assets/fonts/clock/mono.ttf',
  'assets/icons/icon-192.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(PRECACHE.map((url) => new Request(url, { cache: 'reload' })))));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(caches.keys()
    .then((keys) => Promise.all(keys.filter((key) => key.startsWith(PREFIX) && key !== CACHE).map((key) => caches.delete(key))))
    .then(() => self.clients.claim()));
});

// The page asks for this when the person presses "reload" on the "new version" bar.
self.addEventListener('message', (event) => { if (event.data === 'SKIP_WAITING') { self.skipWaiting(); } });

async function keep(request, response) {
  // An HTML answer to an asset address is the application's error page, not the file.
  if (response.ok && response.type === 'basic' && !(response.headers.get('Content-Type') ?? '').includes('text/html')) {
    const cache = await caches.open(CACHE);
    await cache.put(request, response.clone());
  }
  return response;
}

async function networkFirst(request) {
  try { return await keep(request, await fetch(request)); } catch (error) {
    const stored = await caches.match(request);
    if (stored) { return stored; }
    throw error;
  }
}

async function cacheFirst(request) { return (await caches.match(request)) ?? keep(request, await fetch(request)); }

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') { return; }
  const url = new URL(request.url);
  if (url.origin !== self.location.origin || !url.pathname.startsWith(SCOPE)) { return; }
  const path = url.pathname.slice(SCOPE.length);
  if (path === 'api' || path.startsWith('api/')) { return; }
  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).catch(async () => (await caches.match('offline.html')) ?? Response.error()));
  } else if (path.startsWith('assets/fonts/') || path.startsWith('assets/icons/')) {
    event.respondWith(cacheFirst(request));
  } else if (path.startsWith('assets/')) {
    event.respondWith(networkFirst(request));
  }
});
