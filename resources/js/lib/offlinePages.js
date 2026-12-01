/**
 * Copias para abrir la app sin señal (ver public/sw.js).
 *
 * Cada pantalla que se puede abrir sin conexión (Chats y Mis repartos) le pasa
 * al service worker su dirección y los archivos que usa. La versión (huella de
 * los archivos compilados) le sirve para olvidar los archivos viejos.
 */
const PAGES = ['/chat', '/delivery'];
const MIN_GAP_MS = 60 * 1000;

function currentAssets() {
    const urls = [
        ...performance.getEntriesByType('resource').map((e) => e.name),
        ...[...document.querySelectorAll('script[src], link[rel="stylesheet"], link[rel="modulepreload"]')].map((el) => el.src || el.href),
    ];
    return [...new Set(urls.filter((u) => u && new URL(u, location.origin).origin === location.origin && /\/(build|icons)\//.test(u)))];
}

function buildId(version) {
    if (version) return String(version);
    const entry = document.querySelector('script[type="module"][src*="/build/assets/"]');
    return entry ? entry.src : null;
}

function recentlySaved(page) {
    try {
        const last = Number(sessionStorage.getItem(`offline:${page}`) || 0);
        if (Date.now() - last < MIN_GAP_MS) return true;
        sessionStorage.setItem(`offline:${page}`, String(Date.now()));
    } catch {
        /* sin almacenamiento: se guarda cada vez */
    }
    return false;
}

/** Guarda la pantalla para abrirla sin señal. Como mucho una vez por minuto por pantalla. */
export async function cachePage(page, version = null) {
    if (!PAGES.includes(page) || !('serviceWorker' in navigator) || !navigator.onLine || recentlySaved(page)) return;
    try {
        await navigator.serviceWorker.register('/sw.js', { scope: '/' });
        const reg = await navigator.serviceWorker.ready;
        reg.active?.postMessage({ type: 'cache-page', page, assets: currentAssets(), build: buildId(version) });
    } catch {
        // Sin service worker la pantalla funciona igual, solo que no abre sin señal.
    }
}
