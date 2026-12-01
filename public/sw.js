/*
 * Service worker del panel:
 *  - Muestra las alertas push aunque la pestaña esté cerrada.
 *  - Guarda la pantalla «Mis repartos» y sus archivos para que el repartidor la
 *    abra sin señal. Solo esa pantalla; se borra al cerrar sesión.
 */
const PAGE_CACHE = 'reparto-pagina-v1';
const ASSET_CACHE = 'reparto-archivos-v1';
const OFFLINE_PAGE = '/delivery';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

const isAsset = (url) => url.pathname.startsWith('/build/') || url.pathname.startsWith('/icons/');

self.addEventListener('fetch', (event) => {
    const req = event.request;
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;

    // Al salir o volver al login se borra la copia de la pantalla.
    if ((req.method === 'POST' && url.pathname === '/logout') || (req.mode === 'navigate' && url.pathname === '/login')) {
        event.waitUntil(caches.delete(PAGE_CACHE));
        return;
    }
    if (req.method !== 'GET') return;

    // Pantalla del repartidor: primero la red; sin señal, la última copia.
    if (req.mode === 'navigate' && url.pathname === OFFLINE_PAGE && !url.search) {
        event.respondWith(
            fetch(req)
                .then((res) => {
                    const toLogin = res.redirected && new URL(res.url).pathname.startsWith('/login');
                    if (toLogin) caches.delete(PAGE_CACHE);
                    else if (res.ok) {
                        const copy = res.clone();
                        caches.open(PAGE_CACHE).then((c) => c.put(OFFLINE_PAGE, copy));
                    }
                    return res;
                })
                .catch(() => caches.match(OFFLINE_PAGE, { cacheName: PAGE_CACHE }).then((hit) => hit || Response.error())),
        );
        return;
    }

    // Archivos compilados (llevan huella en el nombre): de la copia si existe.
    if (isAsset(url)) {
        event.respondWith(
            caches.open(ASSET_CACHE).then(async (cache) => {
                const hit = await cache.match(req);
                if (hit) return hit;
                const res = await fetch(req);
                if (res.ok) cache.put(req, res.clone());
                return res;
            }),
        );
    }
});

// La pantalla avisa qué archivos usa para guardarlos (y olvidar los de versiones viejas).
self.addEventListener('message', (event) => {
    const data = event.data || {};
    if (data.type !== 'cache-delivery') return;
    const urls = (data.assets || []).filter((u) => isAsset(new URL(u, self.location.origin)));
    event.waitUntil((async () => {
        const assets = await caches.open(ASSET_CACHE);
        const keep = new Set(urls.map((u) => new URL(u, self.location.origin).href));
        for (const req of await assets.keys()) {
            if (!keep.has(req.url)) await assets.delete(req);
        }
        await Promise.all(urls.map((u) => assets.match(u).then((hit) => hit || assets.add(u).catch(() => {}))));
        const res = await fetch(OFFLINE_PAGE, { credentials: 'same-origin', headers: { Accept: 'text/html' } }).catch(() => null);
        if (res && res.ok && !res.redirected) await (await caches.open(PAGE_CACHE)).put(OFFLINE_PAGE, res);
    })());
});

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { title: 'Nueva alerta', body: event.data ? event.data.text() : '' };
    }

    event.waitUntil(
        self.registration.showNotification(data.title || 'Nueva alerta', {
            body: data.body || '',
            tag: data.tag || undefined,
            renotify: Boolean(data.tag),
            icon: '/icons/icon-192.png',
            badge: '/icons/icon-192.png',
            requireInteraction: data.severity === 'critica',
            data: { url: data.url || '/dashboard' },
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(event.notification.data?.url || '/dashboard', self.location.origin).href;

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            for (const client of windows) {
                if (client.url.startsWith(self.location.origin) && 'focus' in client) {
                    client.navigate(url);
                    return client.focus();
                }
            }
            return self.clients.openWindow(url);
        }),
    );
});
