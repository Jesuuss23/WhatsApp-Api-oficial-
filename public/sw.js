/*
 * Service worker del panel:
 *  - Muestra las alertas push aunque la pestaña esté cerrada.
 *  - Guarda la última copia de «Chats» (/chat) y «Mis repartos» (/delivery), y
 *    sus archivos, para abrir la app sin señal. Solo esas pantallas; las copias
 *    se borran al cerrar sesión o al volver al login.
 */
const PAGE_CACHE = 'panel-paginas-v2';
const ASSET_CACHE = 'panel-archivos-v2';
const OLD_CACHES = ['reparto-pagina-v1', 'reparto-archivos-v1'];
const OFFLINE_PAGES = ['/chat', '/delivery'];
const BUILD_KEY = '/__build__';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) =>
    event.waitUntil(Promise.all(OLD_CACHES.map((name) => caches.delete(name))).then(() => self.clients.claim())),
);

const isAsset = (url) => url.pathname.startsWith('/build/') || url.pathname.startsWith('/icons/');
const forgetPages = () => caches.delete(PAGE_CACHE);

async function savedPages() {
    const cache = await caches.open(PAGE_CACHE);
    const found = [];
    for (const path of OFFLINE_PAGES) if (await cache.match(path)) found.push(path);
    return found;
}

/** Guarda la respuesta solo si es la pantalla pedida (no un desvío al login u otra página). */
function remember(path, res) {
    const finalPath = new URL(res.url || path, self.location.origin).pathname;
    if (finalPath.startsWith('/login')) return forgetPages();
    if (!res.ok || finalPath !== path) return Promise.resolve();
    const copy = res.clone();
    return caches.open(PAGE_CACHE).then((c) => c.put(path, copy));
}

const offlineHtml = (pages) => `<!doctype html><html lang="es"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>Sin conexión</title>
<style>body{font-family:system-ui,sans-serif;margin:0;min-height:100vh;display:grid;place-items:center;background:#f8fafc;color:#0f172a}
main{max-width:22rem;padding:1.5rem;text-align:center}a{display:block;margin-top:.75rem;padding:.7rem;border-radius:.6rem;background:#16a34a;color:#fff;text-decoration:none}
button{margin-top:.75rem;padding:.7rem;width:100%;border:1px solid #cbd5e1;border-radius:.6rem;background:#fff;font:inherit}
@media (prefers-color-scheme:dark){body{background:#0f172a;color:#e2e8f0}button{background:#1e293b;color:#e2e8f0;border-color:#334155}}</style></head>
<body><main><h1>Sin conexión</h1><p>No hay señal y esta pantalla no está guardada en el teléfono.</p>
${pages.map((p) => `<a href="${p}">Ver la última copia de ${p === '/chat' ? 'Chats' : 'Mis repartos'}</a>`).join('')}
<button onclick="location.reload()">Reintentar</button></main></body></html>`;

/** Sin señal: la copia de esa misma pantalla, o la de chats o repartos, o un aviso. */
async function offlineFallback(path) {
    const cache = await caches.open(PAGE_CACHE);
    const same = OFFLINE_PAGES.includes(path) ? await cache.match(path) : null;
    if (same) return same;
    const pages = await savedPages();
    // Por ejemplo, una notificación que abre /chat/15: se muestra la bandeja guardada.
    const related = pages.find((p) => path.startsWith(p + '/'));
    if (related) return cache.match(related);
    return new Response(offlineHtml(pages), { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
}

self.addEventListener('fetch', (event) => {
    const req = event.request;
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;

    // Al salir o volver al login se borran las copias.
    if ((req.method === 'POST' && url.pathname === '/logout') || (req.mode === 'navigate' && url.pathname === '/login')) {
        event.waitUntil(forgetPages());
        return;
    }
    if (req.method !== 'GET') return;

    if (req.mode === 'navigate') {
        const cacheable = OFFLINE_PAGES.includes(url.pathname) && !url.search;
        event.respondWith(
            fetch(req)
                .then((res) => {
                    // Un desvío (por ejemplo, sesión vencida) llega opaco y no se guarda.
                    if (cacheable) event.waitUntil(remember(url.pathname, res));
                    return res;
                })
                .catch(() => offlineFallback(url.pathname)),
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

/*
 * La pantalla avisa qué archivos usa y su versión. Con una versión nueva se
 * vacía la copia de archivos (así no se acumulan los de versiones viejas) y se
 * guardan los de ahora. `cache-delivery` es el aviso de versiones anteriores.
 */
self.addEventListener('message', (event) => {
    const data = event.data || {};
    if (data.type !== 'cache-page' && data.type !== 'cache-delivery') return;
    const page = data.type === 'cache-delivery' ? '/delivery' : data.page;
    if (!OFFLINE_PAGES.includes(page)) return;
    const urls = (data.assets || []).filter((u) => isAsset(new URL(u, self.location.origin)));

    event.waitUntil((async () => {
        const assets = await caches.open(ASSET_CACHE);
        if (data.build) {
            const current = await assets.match(BUILD_KEY).then((r) => (r ? r.text() : null));
            if (current !== data.build) {
                for (const req of await assets.keys()) await assets.delete(req);
                await assets.put(BUILD_KEY, new Response(data.build));
            }
        }
        await Promise.all(urls.map((u) => assets.match(u).then((hit) => hit || assets.add(u).catch(() => {}))));
        const res = await fetch(page, { credentials: 'same-origin', headers: { Accept: 'text/html' } }).catch(() => null);
        if (res) await remember(page, res);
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
