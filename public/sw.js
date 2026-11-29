/**
 * Queen's Palace Offline App-Shell Service Worker
 *
 * Strategy:
 * - Navigation (`index.html`): Network-first with cached shell fallback so new Vercel
 *   deployments take effect immediately when online, while Cashier/Kitchen/Admin tabs
 *   still boot/refresh over restaurant LAN during a Starlink internet outage.
 * - Hashed static assets (`/assets/*`, fonts, logo): Cache-first (`qep-shell-v2`).
 * - API & SSE (`/api/*`, `/v2/*`, `/uploads/*`): NEVER intercepted or cached by SW —
 *   all API routing and failover are controlled explicitly by `connectivityManager`.
 */

const CACHE_NAME = 'qep-app-shell-v2';
const PRECACHE_URLS = ['/', '/index.html', '/queen-logo.png', '/manifest.webmanifest'];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches
      .open(CACHE_NAME)
      .then((cache) => cache.addAll(PRECACHE_URLS).catch(() => {}))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) =>
        Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k)))
      )
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);

  // Never intercept API, SSE, or cross-origin backend calls
  if (
    url.origin !== self.location.origin ||
    url.pathname.startsWith('/api/') ||
    url.pathname.startsWith('/v2/') ||
    url.pathname.startsWith('/uploads/')
  ) {
    return;
  }

  // SPA navigation requests: Network-first -> fallback to cached `/index.html`
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request)
        .then((res) => {
          if (res.ok) {
            const clone = res.clone();
            caches.open(CACHE_NAME).then((cache) => cache.put('/index.html', clone));
          }
          return res;
        })
        .catch(async () => {
          const cached = await caches.match('/index.html');
          return cached || Response.error();
        })
    );
    return;
  }

  // Versioned Vite assets (`/assets/*`) & icons: Cache-first
  if (
    url.pathname.startsWith('/assets/') ||
    url.pathname.endsWith('.png') ||
    url.pathname.endsWith('.ico') ||
    url.pathname.endsWith('.woff2')
  ) {
    event.respondWith(
      caches.match(request).then((cached) => {
        if (cached) return cached;
        return fetch(request).then((res) => {
          if (res.ok) {
            const clone = res.clone();
            caches.open(CACHE_NAME).then((cache) => cache.put(request, clone));
          }
          return res;
        });
      })
    );
  }
});
