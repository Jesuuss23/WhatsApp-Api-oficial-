/**
 * Borradores de la caja de escritura, uno por chat, guardados en el navegador.
 * Se borran al enviar y los de más de 7 días se descartan.
 */
import { ref } from 'vue';

const KEY = 'inbox:drafts';
/** Sube con cada cambio, para que la lista vuelva a mirar qué chats tienen borrador. */
export const draftVersion = ref(0);
const MAX_AGE = 7 * 24 * 3600 * 1000;
const MAX_DRAFTS = 50;

function load() {
    try {
        const all = JSON.parse(localStorage.getItem(KEY) || '{}');
        return all && typeof all === 'object' ? all : {};
    } catch {
        return {};
    }
}

function store(all) {
    try {
        const now = Date.now();
        const kept = Object.entries(all)
            .filter(([, d]) => d?.text && now - d.at < MAX_AGE)
            .sort((a, b) => b[1].at - a[1].at)
            .slice(0, MAX_DRAFTS);
        localStorage.setItem(KEY, JSON.stringify(Object.fromEntries(kept)));
    } catch {
        /* sin almacenamiento: el borrador solo vive mientras el chat está abierto */
    }
}

export function readDraft(id) {
    const draft = load()[id];
    return draft && Date.now() - draft.at < MAX_AGE ? draft.text : '';
}

export function saveDraft(id, text) {
    const all = load();
    if (text && text.trim() && !text.startsWith('/')) {
        all[id] = { text, at: Date.now() };
    } else {
        delete all[id];
    }
    store(all);
    draftVersion.value++;
}

export function clearDraft(id) {
    saveDraft(id, '');
}

/** Texto del borrador de un chat, para mostrarlo en la lista (reactivo). */
export function draftPreview(id) {
    void draftVersion.value;
    return readDraft(id);
}
