/* EagleEye service worker.
 * Caches only public, versioned files (the app's code, fonts, icons) so the app opens fast.
 * Pages and API responses hold private data and are never cached: they always come from the server.
 * With no connection, page loads show /offline.html. */
const VERSION = 'ee-v1';
const STATIC = `${VERSION}-static`;
const PRECACHE = ['/offline.html', '/pwa/icon-192.png', '/pwa/favicon-32.png', '/brand/eagleeye-icon.svg', '/brand/eagleeye-wordmark.svg'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(STATIC).then((c) => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => !k.startsWith(VERSION)).map((k) => caches.delete(k))))
            .then(() => self.clients.claim()),
    );
});

const isStatic = (url) => url.pathname.startsWith('/build/assets/') || url.pathname.startsWith('/pwa/') || url.pathname.startsWith('/brand/');

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return; // Razorpay and other sites: untouched

    if (req.mode === 'navigate') {
        // Always the network; never store the page (it contains account data).
        event.respondWith(fetch(req).catch(() => caches.match('/offline.html')));
        return;
    }

    if (isStatic(url)) {
        // Build files have a content hash in their name, so a cached copy is always correct.
        event.respondWith(
            caches.match(req).then((hit) => hit || fetch(req).then((res) => {
                if (res.ok) {
                    const copy = res.clone();
                    caches.open(STATIC).then((c) => c.put(req, copy));
                }
                return res;
            })),
        );
    }
    // Everything else (API calls, receipts, downloads) goes straight to the network.
});
