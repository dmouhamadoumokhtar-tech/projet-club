/**
 * Service Worker — CSLMDB Attendance Manager (Mode hors-ligne agent de pointage)
 * Met en cache la page scanner de l'agent + ses dépendances statiques pour fonctionner sans connexion.
 */
const CACHE_NAME = 'cslmdb-pointage-v1';
const STATIC_ASSETS = [
    '/css/style.css',
    '/assets/logo-cslmdb.png',
    '/assets/default-avatar.svg',
    'https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => {
            return Promise.allSettled(STATIC_ASSETS.map((url) => cache.add(url)));
        }).then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => {
            return Promise.all(
                keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k))
            );
        }).then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;

    const url = new URL(req.url);

    // Ne jamais mettre en cache les endpoints AJAX temps réel ou pack hors-ligne
    if (url.searchParams.has('ajax_scan') || url.searchParams.has('ajax_list') || url.searchParams.has('ajax_offline_pack') || url.searchParams.has('ajax_live')) {
        return;
    }

    // Navigation sur /pointage-agent.php : Network-First avec repli Cache
    if (url.origin === self.location.origin && url.pathname.endsWith('/pointage-agent.php')) {
        event.respondWith(
            fetch(req).then((resp) => {
                if (resp && resp.ok) {
                    const clone = resp.clone();
                    caches.open(CACHE_NAME).then((cache) => cache.put(req, clone));
                }
                return resp;
            }).catch(() => {
                return caches.match(req).then((cached) => {
                    return cached || caches.match('/pointage-agent.php');
                });
            })
        );
        return;
    }

    // Ressources statiques utiles hors-ligne (CSS, images, script html5-qrcode)
    const isStatic = (url.origin === self.location.origin && (url.pathname.startsWith('/css/') || url.pathname.startsWith('/assets/')))
        || url.href.includes('html5-qrcode');
    if (isStatic) {
        event.respondWith(
            caches.match(req).then((cached) => {
                return cached || fetch(req).then((resp) => {
                    if (resp && (resp.ok || resp.type === 'opaque')) {
                        const clone = resp.clone();
                        caches.open(CACHE_NAME).then((cache) => cache.put(req, clone));
                    }
                    return resp;
                });
            })
        );
    }
});
