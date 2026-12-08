import { markRaw, reactive } from 'vue';
import axios from 'axios';

/**
 * Estado del teléfono web, fuera de los componentes: así la llamada sigue
 * viva aunque Inertia cambie de página (el layout se vuelve a montar).
 */
export const phone = reactive({
    status: 'off', // off | connecting | ready | error
    error: null,
    provider: null,
    available: false,
    online: 0,
    calls: [],
});

let device = null;
let heartbeat = null;
let seq = 0;

async function fetchToken() {
    const { data } = await axios.get(route('phone.token'));
    return data;
}

export async function startPhone(provider) {
    if (phone.status === 'connecting' || phone.status === 'ready') return;
    phone.status = 'connecting';
    phone.error = null;
    phone.provider = provider;

    try {
        const config = await fetchToken();
        phone.available = !!config.available;
        const adapter = config.provider === 'telnyx' ? await import('./telnyx.js') : await import('./twilio.js');
        device = await adapter.start({
            token: config.token,
            onIncoming,
            onError: (msg) => (phone.error = msg),
            refreshToken: async () => (await fetchToken()).token,
        });
        phone.status = 'ready';
        beat();
        heartbeat = setInterval(beat, 45000);
    } catch (e) {
        phone.status = 'error';
        phone.error = e?.response?.data?.message || e?.message || 'No se pudo conectar el teléfono.';
    }
}

export function stopPhone() {
    clearInterval(heartbeat);
    device?.destroy();
    device = null;
    phone.status = 'off';
}

async function beat(available = null) {
    try {
        const { data } = await axios.post(route('phone.presence'), available === null ? {} : { available });
        phone.available = data.available;
        phone.online = data.online;
    } catch {
        /* sin conexión: se reintenta en el próximo latido */
    }
}

export function setAvailable(value) {
    phone.available = value;
    return beat(value);
}

function addCall(data, handle = null) {
    const call = reactive({
        key: ++seq,
        direction: 'inbound',
        number: '',
        name: null,
        city: null,
        call_id: null,
        contact_id: null,
        conversation_id: null,
        state: 'ringing', // ringing | connecting | active | ended
        muted: false,
        answeredAt: null,
        handle: handle ? markRaw(handle) : null,
        ...data,
    });
    phone.calls.push(call);
    if (handle) watchEnd(call);
    return call;
}

function watchEnd(call) {
    call.handle.onEnd(() => {
        call.state = 'ended';
        setTimeout(() => {
            const i = phone.calls.indexOf(call);
            if (i !== -1) phone.calls.splice(i, 1);
        }, 2500);
    });
}

function onIncoming(handle) {
    // Saliente: el sistema primero llama al navegador del agente; se contesta solo.
    const pending = phone.calls.find((c) => c.state === 'connecting' && !c.handle);
    if (pending) {
        pending.handle = markRaw(handle);
        watchEnd(pending);
        handle.accept();
        pending.state = 'active';
        pending.answeredAt = Date.now();
        return;
    }

    const call = addCall({ direction: 'inbound', number: handle.from, state: 'ringing' }, handle);
    axios.get(route('phone.lookup'), { params: { from: handle.from } })
        .then(({ data }) => {
            Object.assign(call, { name: data.name, city: data.city, call_id: data.call_id, contact_id: data.contact_id, conversation_id: data.conversation_id });
            if (call.state === 'active') markAnswered(call);
        })
        .catch(() => {});
}

function markAnswered(call) {
    if (call.call_id && !call.reported) {
        call.reported = true;
        axios.post(route('phone.answered', call.call_id)).catch(() => {});
    }
}

export function accept(call) {
    call.handle?.accept();
    call.state = 'active';
    call.answeredAt = Date.now();
    markAnswered(call);
}

export function reject(call) {
    call.handle?.reject();
}

export function hangup(call) {
    if (call.handle) call.handle.hangup();
    else call.state = 'ended';
}

export function toggleMute(call) {
    call.muted = !call.muted;
    call.handle?.mute(call.muted);
}

export function sendDigit(call, digit) {
    call.handle?.digits?.(digit);
}

/** Llamar a un cliente: primero timbra este navegador y luego se marca al cliente. */
export async function dial(number, { contactId = null, name = null } = {}) {
    if (phone.status !== 'ready') throw new Error('El teléfono web no está conectado.');
    const call = addCall({ direction: 'outbound', number, name, contact_id: contactId, state: 'connecting' });
    try {
        const { data } = await axios.post(route('phone.dial'), { number, contact_id: contactId });
        Object.assign(call, { call_id: data.call_id, number: data.to });
        // Si en 45 s no llega la llamada al navegador, se da por fallida.
        setTimeout(() => {
            if (call.state === 'connecting' && !call.handle) {
                call.state = 'ended';
                call.error = 'No se pudo conectar la llamada.';
                setTimeout(() => phone.calls.splice(phone.calls.indexOf(call), 1), 3000);
            }
        }, 45000);
    } catch (e) {
        call.state = 'ended';
        call.error = e?.response?.data?.message || 'No se pudo iniciar la llamada.';
        setTimeout(() => {
            const i = phone.calls.indexOf(call);
            if (i !== -1) phone.calls.splice(i, 1);
        }, 4000);
    }
    return call;
}
