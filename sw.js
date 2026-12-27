const CACHE_NAME = 'pulse-pwa-v9.1-rc1';
const STATIC_ASSETS = [
    './manifest.json',
    './offline.html',
    './assets/icons/icon-192.svg'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS)).then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (new URL(req.url).origin !== self.location.origin || req.method !== 'GET' || req.url.includes('/api/') || req.url.includes('/media.php')) return;

    if (req.mode === 'navigate') {
        event.respondWith(fetch(req).catch(() => caches.match('./offline.html')));
        return;
    }

    if (req.url.includes('/assets/')) {
        event.respondWith(
            caches.match(req).then((cached) => cached || fetch(req).then((resp) => {
                if (resp.ok && resp.type === 'basic') {
                    const copy = resp.clone();
                    caches.open(CACHE_NAME).then((c) => c.put(req, copy)).catch(() => {});
                }
                return resp;
            }))
        );
    }
});

self.addEventListener('push', (event) => {
    let data = { title: 'Пульс', body: 'У вас новое уведомление!', url: './notifications.php' };
    try {
        if (event.data) data = Object.assign(data, event.data.json());
    } catch (_) {}
    event.waitUntil(
        self.registration.showNotification(data.title, {
            body: data.body,
            icon: './assets/icons/icon-192.svg',
            badge: './assets/icons/icon-192.svg',
            data: { url: data.url || './notifications.php' }
        })
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const targetUrl = event.notification.data?.url || './notifications.php';
    const url = new URL(targetUrl, self.registration.scope);
    if (url.origin === self.location.origin) event.waitUntil(clients.openWindow(url.href));
});
