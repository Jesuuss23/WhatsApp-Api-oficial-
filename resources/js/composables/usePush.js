import axios from 'axios';
import { ref } from 'vue';

// Estado compartido entre la campana y la página de alertas.
const supported = typeof window !== 'undefined'
    && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
const permission = ref(supported ? Notification.permission : 'unsupported');
const subscribed = ref(false);
let registration = null;

function keyToBytes(base64) {
    const padding = '='.repeat((4 - (base64.length % 4)) % 4);
    const raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
}

async function register() {
    if (!supported) return null;
    if (!registration) {
        registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
        const current = await registration.pushManager.getSubscription();
        subscribed.value = Boolean(current);
    }
    return registration;
}

async function subscribe(vapidKey) {
    if (!supported) throw new Error('Este navegador no permite notificaciones push.');
    if (!window.isSecureContext) throw new Error('Las notificaciones push necesitan HTTPS.');
    if (!vapidKey) throw new Error('Falta la llave del servidor para notificaciones.');

    permission.value = await Notification.requestPermission();
    if (permission.value !== 'granted') {
        throw new Error('Bloqueaste las notificaciones. Actívalas desde el candado de la barra de direcciones.');
    }

    const reg = await register();
    const sub = (await reg.pushManager.getSubscription())
        || (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyToBytes(vapidKey) }));

    await axios.post('/push-subscriptions', sub.toJSON());
    subscribed.value = true;
}

async function unsubscribe() {
    const reg = await register();
    const sub = await reg?.pushManager.getSubscription();
    if (sub) {
        await axios.delete('/push-subscriptions', { data: { endpoint: sub.endpoint } }).catch(() => {});
        await sub.unsubscribe();
    }
    subscribed.value = false;
}

export function usePush() {
    return { supported, permission, subscribed, register, subscribe, unsubscribe };
}
