<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import {
    Delete, Grid3x3, Loader2, MessageSquare, Mic, MicOff, Phone, PhoneCall, PhoneIncoming, PhoneOff, PhoneOutgoing, X,
} from 'lucide-vue-next';
import { accept, dial, hangup, phone, reject, sendDigit, setAvailable, startPhone, toggleMute } from '@/lib/phone/store';

/**
 * Teléfono web flotante: disponibilidad, llamadas entrantes (varias a la vez),
 * llamada en curso y marcador. El estado vive en lib/phone/store.js.
 */
const page = usePage();
const config = computed(() => page.props.telephony);

const now = ref(Date.now());
let tick = null;
onMounted(() => {
    if (config.value?.browser) startPhone(config.value.provider);
    tick = setInterval(() => (now.value = Date.now()), 1000);
});
onBeforeUnmount(() => clearInterval(tick));

const ringing = computed(() => phone.calls.filter((c) => c.state === 'ringing'));
const others = computed(() => phone.calls.filter((c) => c.state !== 'ringing'));

function elapsed(call) {
    if (!call.answeredAt) return '';
    const s = Math.max(0, Math.floor((now.value - call.answeredAt) / 1000));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

const pad = ref(false);
const number = ref('');
const padFor = ref(null); // llamada activa a la que se mandan tonos
const keys = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'];
const dialError = ref(null);

function press(k) {
    if (padFor.value) sendDigit(padFor.value, k);
    else number.value += k;
}

async function call() {
    dialError.value = null;
    const n = number.value.trim();
    if (!n) return;
    const c = await dial(n);
    if (c.error) dialError.value = c.error;
    else {
        number.value = '';
        pad.value = false;
    }
}

function openPad(forCall = null) {
    padFor.value = forCall;
    pad.value = !pad.value || forCall !== null;
}

const statusLabel = computed(() => ({
    off: 'Teléfono apagado',
    connecting: 'Conectando…',
    ready: phone.available ? 'Disponible' : 'No disponible',
    error: 'Sin conexión',
})[phone.status]);
const statusDot = computed(() => (phone.status === 'ready' ? (phone.available ? 'bg-success' : 'bg-fg-subtle') : phone.status === 'error' ? 'bg-danger' : 'bg-warning'));
</script>

<template>
    <div v-if="config?.browser" class="pointer-events-none fixed bottom-20 right-3 z-[60] flex w-[min(22rem,calc(100vw-1.5rem))] flex-col items-end gap-2 md:bottom-4 md:right-4">
        <!-- Entrantes -->
        <TransitionGroup enter-from-class="translate-y-2 opacity-0" enter-active-class="transition duration-200" leave-to-class="opacity-0" leave-active-class="transition duration-150">
            <div v-for="c in ringing" :key="c.key" class="pointer-events-auto w-full overflow-hidden rounded-2xl border border-line bg-surface shadow-pop">
                <div class="flex items-center gap-3 bg-gradient-to-r from-success-soft to-surface p-4">
                    <span class="relative inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-success text-white">
                        <span class="absolute inset-0 animate-ping rounded-full bg-success/40" />
                        <PhoneIncoming class="relative h-5 w-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="text-2xs font-medium uppercase tracking-wide text-success">Llamada entrante</p>
                        <p class="truncate font-semibold text-fg">{{ c.name || c.number }}</p>
                        <p class="truncate text-xs text-fg-subtle"><span v-if="c.name" class="font-mono">{{ c.number }}</span><span v-if="c.city"> · {{ c.city }}</span></p>
                    </div>
                </div>
                <div class="flex items-center gap-2 p-3">
                    <Link v-if="c.conversation_id" :href="route('chat.show', c.conversation_id)" class="ui-link inline-flex items-center gap-1 text-xs"><MessageSquare class="h-3.5 w-3.5" /> Ver chat</Link>
                    <span class="flex-1" />
                    <button type="button" class="inline-flex h-10 items-center gap-1.5 rounded-full bg-danger px-4 text-sm font-medium text-danger-fg hover:opacity-90" @click="reject(c)">
                        <PhoneOff class="h-4 w-4" /> Rechazar
                    </button>
                    <button type="button" class="inline-flex h-10 items-center gap-1.5 rounded-full bg-success px-4 text-sm font-medium text-white hover:opacity-90" @click="accept(c)">
                        <Phone class="h-4 w-4" /> Contestar
                    </button>
                </div>
            </div>
        </TransitionGroup>

        <!-- En curso / conectando / terminadas -->
        <div v-for="c in others" :key="c.key" class="pointer-events-auto w-full rounded-2xl border border-line bg-surface p-3 shadow-pop">
            <div class="flex items-center gap-3">
                <span :class="['inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full', c.state === 'ended' ? 'bg-subtle text-fg-subtle' : 'bg-primary-soft text-primary']">
                    <Loader2 v-if="c.state === 'connecting'" class="h-4 w-4 animate-spin" />
                    <PhoneOutgoing v-else-if="c.direction === 'outbound'" class="h-4 w-4" />
                    <PhoneCall v-else class="h-4 w-4" />
                </span>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-semibold text-fg">{{ c.name || c.number }}</p>
                    <p class="truncate text-xs" :class="c.error ? 'text-danger' : 'text-fg-subtle'">
                        <template v-if="c.error">{{ c.error }}</template>
                        <template v-else-if="c.state === 'connecting'">Conectando… contesta tu navegador y luego marcamos al cliente</template>
                        <template v-else-if="c.state === 'ended'">Llamada terminada</template>
                        <template v-else><span class="tabular-nums">{{ elapsed(c) }}</span><span v-if="c.name" class="font-mono"> · {{ c.number }}</span></template>
                    </p>
                </div>
                <template v-if="c.state === 'active'">
                    <button type="button" :class="['inline-flex h-9 w-9 items-center justify-center rounded-full', c.muted ? 'bg-warning-soft text-warning' : 'text-fg-muted hover:bg-subtle']"
                        :title="c.muted ? 'Activar micrófono' : 'Silenciar'" @click="toggleMute(c)">
                        <MicOff v-if="c.muted" class="h-4 w-4" /><Mic v-else class="h-4 w-4" />
                    </button>
                    <button type="button" class="inline-flex h-9 w-9 items-center justify-center rounded-full text-fg-muted hover:bg-subtle" title="Teclado" @click="openPad(c)">
                        <Grid3x3 class="h-4 w-4" />
                    </button>
                </template>
                <button v-if="c.state !== 'ended'" type="button" class="inline-flex h-9 w-9 items-center justify-center rounded-full bg-danger text-danger-fg hover:opacity-90" title="Colgar" @click="hangup(c)">
                    <PhoneOff class="h-4 w-4" />
                </button>
            </div>
            <Link v-if="c.conversation_id && c.state === 'active'" :href="route('chat.show', c.conversation_id)" class="ui-link mt-2 inline-flex items-center gap-1 text-xs"><MessageSquare class="h-3.5 w-3.5" /> Abrir chat del cliente</Link>
        </div>

        <!-- Marcador -->
        <div v-if="pad" class="pointer-events-auto w-64 rounded-2xl border border-line bg-surface p-3 shadow-pop">
            <div class="mb-2 flex items-center justify-between">
                <p class="text-xs font-medium text-fg-muted">{{ padFor ? 'Tonos' : 'Llamar a un número' }}</p>
                <button type="button" class="text-fg-subtle hover:text-fg" aria-label="Cerrar" @click="pad = false; padFor = null"><X class="h-4 w-4" /></button>
            </div>
            <div v-if="!padFor" class="mb-2 flex items-center gap-1 rounded-lg border border-line px-2">
                <input v-model="number" type="tel" placeholder="+51987654321" class="w-full border-0 bg-transparent px-0 py-2 font-mono text-sm text-fg focus:ring-0" @keydown.enter="call" />
                <button v-if="number" type="button" class="text-fg-subtle hover:text-fg" aria-label="Borrar" @click="number = number.slice(0, -1)"><Delete class="h-4 w-4" /></button>
            </div>
            <div class="grid grid-cols-3 gap-1.5">
                <button v-for="k in keys" :key="k" type="button" class="h-10 rounded-xl bg-subtle text-base font-medium text-fg hover:bg-line" @click="press(k)">{{ k }}</button>
            </div>
            <p v-if="dialError" class="mt-2 text-xs text-danger">{{ dialError }}</p>
            <button v-if="!padFor" type="button" :disabled="!number || phone.status !== 'ready'"
                class="mt-2 inline-flex h-10 w-full items-center justify-center gap-1.5 rounded-xl bg-success text-sm font-medium text-white hover:opacity-90 disabled:opacity-50" @click="call">
                <Phone class="h-4 w-4" /> Llamar
            </button>
        </div>

        <!-- Estado -->
        <div class="pointer-events-auto flex items-center gap-1 rounded-full border border-line bg-surface p-1 shadow-pop">
            <button type="button" class="flex items-center gap-2 rounded-full py-1.5 pl-3 pr-3 text-xs font-medium text-fg hover:bg-subtle"
                :title="phone.error || (phone.available ? 'Pulsa para dejar de recibir llamadas' : 'Pulsa para recibir llamadas')"
                :disabled="phone.status !== 'ready'" @click="setAvailable(!phone.available)">
                <span :class="['h-2 w-2 rounded-full', statusDot]" />
                {{ statusLabel }}
            </button>
            <button v-if="phone.status === 'error'" type="button" class="rounded-full px-2 py-1.5 text-xs text-primary hover:bg-subtle" @click="startPhone(config.provider)">Reintentar</button>
            <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-primary text-primary-fg hover:bg-primary-hover" title="Marcar un número"
                :disabled="phone.status !== 'ready'" @click="openPad()">
                <Phone class="h-4 w-4" />
            </button>
        </div>
    </div>
</template>
