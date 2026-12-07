/**
 * Entregas hechas sin señal.
 *
 * Al confirmar una entrega se guarda en el teléfono (IndexedDB) con su foto ya
 * comprimida y la hora real. Se intenta subir enseguida; si no hay conexión, se
 * reintenta al volver la señal, al abrir la pantalla y cada 30 segundos. Cada
 * entrega lleva un identificador propio, así el servidor no la registra dos veces
 * aunque el teléfono la reenvíe.
 */
import axios from 'axios';
import { reactive } from 'vue';
import { cachePage } from '@/lib/offlinePages';

const DB_NAME = 'reparto';
const STORE = 'pendientes';
const ARRIVALS_STORE = 'llegadas';

export const queueState = reactive({ items: [], arrivalItems: [], syncing: false, online: typeof navigator === 'undefined' ? true : navigator.onLine, needsLogin: false });

function openDb() {
    return new Promise((resolve, reject) => {
        const req = indexedDB.open(DB_NAME, 2);
        req.onupgradeneeded = () => {
            const db = req.result;
            if (!db.objectStoreNames.contains(STORE)) db.createObjectStore(STORE, { keyPath: 'ref' });
            if (!db.objectStoreNames.contains(ARRIVALS_STORE)) db.createObjectStore(ARRIVALS_STORE, { keyPath: 'ref' });
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}

async function tx(mode, fn, storeName = STORE) {
    const db = await openDb();
    return new Promise((resolve, reject) => {
        const t = db.transaction(storeName, mode);
        const store = t.objectStore(storeName);
        const result = fn(store);
        t.oncomplete = () => { const value = result?.result ?? result; db.close(); resolve(value); };
        t.onerror = () => { db.close(); reject(t.error); };
    });
}

export async function refresh() {
    try {
        const [items, arrivals] = await Promise.all([
            tx('readonly', (s) => s.getAll()),
            tx('readonly', (s) => s.getAll(), ARRIVALS_STORE),
        ]);
        queueState.items = (items || []).map(({ blob, ...rest }) => rest);
        queueState.arrivalItems = arrivals || [];
    } catch {
        queueState.items = [];
        queueState.arrivalItems = [];
    }
    return queueState.items;
}

const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'r' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10));

/** Achica la foto (máx. 1600 px, JPEG) para que suba aunque la señal sea mala. */
export async function compress(file, max = 1600, quality = 0.72) {
    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, max / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((r) => canvas.toBlob(r, 'image/jpeg', quality));
        return blob && blob.size < file.size ? blob : file;
    } catch {
        return file;
    }
}

/** Guarda la entrega en el teléfono y trata de subirla. */
export async function enqueue({ orderId, clientName, file, cashAmount, note }) {
    const blob = await compress(file);
    const item = {
        ref: uuid(),
        orderId,
        clientName,
        blob,
        cashAmount: cashAmount ?? null,
        note: note || null,
        deliveredAt: new Date().toISOString(),
        attempts: 0,
        error: null,
    };
    await tx('readwrite', (s) => s.put(item));
    await refresh();
    flush();
    return item.ref;
}

/** Guarda la llegada en el teléfono y la sincroniza cuando vuelva la conexión. */
export async function enqueueArrival({ orderId, clientName, arrivedAt, latitude, longitude, accuracy }) {
    const item = {
        ref: uuid(),
        orderId,
        clientName: clientName || '',
        arrivedAt: arrivedAt || new Date().toISOString(),
        latitude: latitude ?? null,
        longitude: longitude ?? null,
        accuracy: accuracy ?? null,
        attempts: 0,
        error: null,
    };
    await tx('readwrite', (s) => s.put(item), ARRIVALS_STORE);
    await refresh();
    await flush();
    return item.ref;
}

export async function discardArrival(ref) {
    await tx('readwrite', (s) => s.delete(ref), ARRIVALS_STORE);
    await refresh();
}

export async function discard(ref) {
    await tx('readwrite', (s) => s.delete(ref));
    await refresh();
}

/** «No entregado»: también se guarda en el teléfono y se sube igual que las entregas. */
export async function enqueueFailure({ orderId, clientName, reason, note }) {
    const item = {
        ref: uuid(),
        kind: 'failed',
        orderId,
        clientName,
        reason,
        note: note || null,
        failedAt: new Date().toISOString(),
        attempts: 0,
        error: null,
    };
    await tx('readwrite', (s) => s.put(item));
    await refresh();
    flush();
    return item.ref;
}

async function send(item) {
    if (item.kind === 'failed') {
        return axios.post(route('delivery.fail', item.orderId), {
            reason: item.reason,
            note: item.note,
            failed_at: item.failedAt,
            offline_ref: item.ref,
        }, { timeout: 30000, headers: { Accept: 'application/json' } });
    }
    const data = new FormData();
    data.append('evidence', item.blob, `entrega-${item.orderId}.jpg`);
    data.append('offline_ref', item.ref);
    data.append('delivered_at', item.deliveredAt);
    if (item.cashAmount !== null && item.cashAmount !== undefined) {
        data.append('cash_received', '1');
        data.append('cash_amount', String(item.cashAmount));
    }
    if (item.note) data.append('note', item.note);
    return axios.post(route('delivery.complete', item.orderId), data, { timeout: 60000, headers: { Accept: 'application/json' } });
}

async function sendArrival(item) {
    return axios.post(route('delivery.arrive', item.orderId), {
        arrived_at: item.arrivedAt,
        arrival_lat: item.latitude,
        arrival_lng: item.longitude,
        arrival_accuracy: item.accuracy,
    }, { timeout: 30000, headers: { Accept: 'application/json' } });
}

let flushing = null;

/** Sube las entregas pendientes, una por una. Devuelve cuántas subió. */
export function flush() {
    if (flushing) return flushing;
    flushing = (async () => {
        let sent = 0;
        if (navigator.onLine) queueState.needsLogin = false;
        queueState.syncing = true;
        try {
            // Llegadas primero: una entrega sin señal puede cerrar la salida antes de sincronizar su hora de llegada.
            const arrivals = await tx('readonly', (s) => s.getAll(), ARRIVALS_STORE);
            for (const item of arrivals || []) {
                if (!navigator.onLine) break;
                try {
                    await sendArrival(item);
                    await tx('readwrite', (s) => s.delete(item.ref), ARRIVALS_STORE);
                    sent++;
                    queueState.needsLogin = false;
                } catch (e) {
                    const status = e.response?.status;
                    if (status === 401 || status === 419) {
                        queueState.needsLogin = true;
                        break;
                    }
                    item.attempts++;
                    item.error = status === 422
                        ? Object.values(e.response.data?.errors || {})[0]?.[0] || e.response.data?.message
                        : null;
                    await tx('readwrite', (s) => s.put(item), ARRIVALS_STORE);
                    if (!status) break;
                }
            }

            if (!queueState.needsLogin && navigator.onLine) {
                const items = await tx('readonly', (s) => s.getAll());
                for (const item of items || []) {
                    if (!navigator.onLine) break;
                    try {
                        await send(item);
                        await tx('readwrite', (s) => s.delete(item.ref));
                        sent++;
                        queueState.needsLogin = false;
                    } catch (e) {
                        const status = e.response?.status;
                        if (status === 401 || status === 419) {
                            queueState.needsLogin = true;
                            break;
                        }
                        item.attempts++;
                        // 422: el servidor la rechazó (pedido cancelado o reasignado); queda a la vista para descartarla.
                        item.error = status === 422 ? Object.values(e.response.data?.errors || {})[0]?.[0] || e.response.data?.message : null;
                        await tx('readwrite', (s) => s.put(item));
                        if (!status) break;
                    }
                }
            }
        } finally {
            queueState.syncing = false;
            flushing = null;
            await refresh();
        }
        return sent;
    })();
    return flushing;
}

let started = false;

/** Activa los reintentos automáticos. `onSent` se llama cuando suben entregas. */
export function startSync(onSent) {
    if (started || typeof window === 'undefined' || !('indexedDB' in window)) return;
    started = true;
    const run = async () => {
        const n = await flush();
        if (n && onSent) onSent(n);
    };
    window.addEventListener('online', () => {
        queueState.online = true;
        run();
    });
    window.addEventListener('offline', () => (queueState.online = false));
    document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && run());
    setInterval(() => (queueState.items.length || queueState.arrivalItems.length) && run(), 30000);
    refresh().then(run);
}

/** Guarda la pantalla del repartidor para abrirla sin señal (service worker). */
export function enableOfflinePage(version = null) {
    return cachePage('/delivery', version);
}
