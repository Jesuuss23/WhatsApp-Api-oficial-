/**
 * Estado de la app instalable: si hay conexión y si se puede instalar.
 *
 * Chrome/Edge/Android avisan con `beforeinstallprompt` (puede llegar antes de que
 * monte cualquier pantalla, por eso se escucha al importar este archivo). En
 * iPhone/iPad no existe ese aviso: se instala desde «Compartir → Agregar a inicio».
 */
import { reactive } from 'vue';

const hasWindow = typeof window !== 'undefined';
let deferred = null;

const standalone = () =>
    hasWindow && (window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true);

// El iPad con iPadOS se presenta como Mac, pero con pantalla táctil.
const ios = hasWindow && (/iPhone|iPad|iPod/.test(navigator.userAgent || '') || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1));

export const pwa = reactive({
    online: hasWindow ? navigator.onLine : true,
    installed: standalone(),
    canPrompt: false,
    ios,
});

if (hasWindow) {
    window.addEventListener('online', () => (pwa.online = true));
    window.addEventListener('offline', () => (pwa.online = false));
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferred = e;
        pwa.canPrompt = true;
    });
    window.addEventListener('appinstalled', () => {
        deferred = null;
        pwa.canPrompt = false;
        pwa.installed = true;
    });
}

/** Abre el diálogo del navegador. Devuelve false si no está disponible (por ejemplo, en iPhone). */
export async function promptInstall() {
    if (!deferred) return false;
    const event = deferred;
    deferred = null;
    pwa.canPrompt = false;
    event.prompt();
    const { outcome } = await event.userChoice.catch(() => ({ outcome: 'dismissed' }));
    if (outcome === 'accepted') pwa.installed = true;
    return true;
}

export function usePwa() {
    return { pwa, promptInstall, canInstall: () => !pwa.installed && (pwa.canPrompt || pwa.ios) };
}
