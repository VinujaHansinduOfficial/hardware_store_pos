// Static-shell-only Service Worker — NEVER caches authenticated PHP responses (shared-till safe).
const CACHE_NAME = 'hwpos-static-v2';
const SHELL_ASSETS = [
    './assets/css/bootstrap.min.css',
    './assets/css/style.css?v=2',
    './assets/js/app.js?v=2',
    './assets/js/offline-sync.js',
    './manifest.webmanifest'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => cache.addAll(SHELL_ASSETS)).catch(() => {})
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k)))
        )
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    if (event.request.method !== 'GET') return;
    const url = new URL(event.request.url);
    if (url.origin !== self.location.origin) return;

    // Never cache PHP / dynamic endpoints so authenticated pages cannot leak across shifts
    if (url.pathname.endsWith('.php') || url.pathname.includes('/ajax/') || url.pathname.includes('/modules/')) {
        return;
    }

    event.respondWith(
        caches.match(event.request).then((cached) => cached || fetch(event.request))
    );
});
