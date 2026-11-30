<script setup>
import axios from 'axios';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import echo from '@/echo';
import { usePush } from '@/composables/usePush';

const page = usePage();
const alerts = computed(() => page.props.alerts || {});
const userId = computed(() => page.props.auth?.user?.id);

const unread = ref(alerts.value.unread ?? 0);
const items = ref([]);
const open = ref(false);
const loaded = ref(false);
const toasts = ref([]);
const push = usePush();
const pushError = ref(null);

// Cada visita de Inertia trae el contador actualizado.
watch(() => page.props.alerts?.unread, (v) => { if (typeof v === 'number') unread.value = v; });

const severityStyle = {
    critica: 'border-l-red-600 bg-red-50',
    alta: 'border-l-orange-500 bg-orange-50/60',
    media: 'border-l-blue-500',
    baja: 'border-l-slate-300',
};

let audioCtx = null;
function beep(severity) {
    if (alerts.value.sound === false) return;
    try {
        audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
        const notes = severity === 'critica' ? [880, 660, 880] : [740, 988];
        notes.forEach((freq, i) => {
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            const t = audioCtx.currentTime + i * 0.16;
            osc.frequency.value = freq;
            osc.type = 'sine';
            gain.gain.setValueAtTime(0.0001, t);
            gain.gain.exponentialRampToValueAtTime(0.25, t + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, t + 0.14);
            osc.connect(gain).connect(audioCtx.destination);
            osc.start(t);
            osc.stop(t + 0.15);
        });
    } catch (e) {
        // El navegador bloquea el audio hasta que el usuario interactúa con la página.
    }
}

function onAlert(n) {
    const item = { ...n, read: false, ago: 'ahora' };
    unread.value += 1;
    if (loaded.value) items.value = [item, ...items.value].slice(0, 15);

    beep(n.severity);

    const toast = { key: n.id, ...item };
    toasts.value = [toast, ...toasts.value].slice(0, 3);
    setTimeout(() => (toasts.value = toasts.value.filter((t) => t.key !== toast.key)), n.severity === 'critica' ? 15000 : 7000);

    // Con la pestaña oculta y sin push activo, se usa la notificación del navegador.
    if (document.hidden && !push.subscribed.value && 'Notification' in window && Notification.permission === 'granted') {
        const native = new Notification(n.title, { body: n.body, tag: n.alert_type, icon: '/icons/icon-192.png' });
        native.onclick = () => { window.focus(); if (n.url) router.visit(n.url); };
    }
}

// El canal queda abierto entre páginas; solo se quita este oyente al desmontar.
let channel = null;
const listener = (n) => { if (n.type === 'system.alert') onAlert(n); };
onMounted(() => {
    push.register().catch(() => {});
    if (!userId.value) return;
    try {
        channel = echo.private(`App.Models.User.${userId.value}`).notification(listener);
    } catch (e) {
        // Sin conexión en tiempo real: el contador se actualiza al navegar.
    }
});

onBeforeUnmount(() => {
    try { channel?.stopListeningForNotification(listener); } catch (e) { /* nada */ }
});

async function toggle() {
    open.value = !open.value;
    if (open.value) {
        const { data } = await axios.get(route('notifications.feed'));
        items.value = data.items;
        unread.value = data.unread;
        loaded.value = true;
    }
}

function visit(item) {
    if (!item.read) {
        axios.post(route('notifications.read', item.id)).catch(() => {});
        item.read = true;
        unread.value = Math.max(0, unread.value - 1);
    }
    open.value = false;
    toasts.value = toasts.value.filter((t) => t.id !== item.id);
    if (item.url) router.visit(item.url);
}

async function readAll() {
    await axios.post(route('notifications.read-all'));
    items.value = items.value.map((i) => ({ ...i, read: true }));
    unread.value = 0;
}

async function enablePush() {
    pushError.value = null;
    try {
        await push.subscribe(alerts.value.vapid);
    } catch (e) {
        pushError.value = e.message;
    }
}
</script>

<template>
    <div class="relative">
        <button type="button" @click="toggle" class="relative inline-flex items-center justify-center h-9 w-9 rounded-xl border border-slate-700 bg-slate-800 text-slate-200 hover:text-white focus:outline-none" aria-label="Alertas">
            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 10-12 0v3.2a2 2 0 01-.6 1.4L4 17h5m6 0a3 3 0 11-6 0" /></svg>
            <span v-if="unread > 0" class="absolute -top-1.5 -right-1.5 min-w-[18px] h-[18px] px-1 rounded-full bg-red-600 text-white text-[10px] font-bold flex items-center justify-center">{{ unread > 99 ? '99+' : unread }}</span>
        </button>

        <div v-if="open" class="fixed inset-0 z-40" @click="open = false"></div>
        <div v-if="open" class="absolute right-0 mt-2 w-[22rem] max-w-[calc(100vw-2rem)] bg-white text-gray-800 rounded-2xl shadow-xl border border-gray-100 z-50 overflow-hidden text-xs">
            <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
                <p class="font-bold text-sm">Alertas</p>
                <button v-if="unread" @click="readAll" class="text-blue-600 font-bold">Marcar todo leído</button>
            </div>

            <div v-if="push.supported && !push.subscribed.value" class="px-4 py-2.5 bg-blue-50 text-blue-900 border-b border-blue-100">
                <button @click="enablePush" class="font-bold underline">Activar notificaciones en este equipo</button>
                <p class="text-blue-800/80">Te avisa aunque la pestaña esté cerrada.</p>
                <p v-if="pushError" class="text-red-600 mt-1">{{ pushError }}</p>
            </div>

            <div class="max-h-96 overflow-y-auto divide-y divide-gray-100">
                <p v-if="loaded && !items.length" class="p-6 text-center text-gray-500">Sin alertas por ahora.</p>
                <p v-if="!loaded" class="p-6 text-center text-gray-400">Cargando…</p>
                <button v-for="item in items" :key="item.id" @click="visit(item)"
                        :class="['w-full text-left px-4 py-2.5 border-l-4 hover:bg-gray-50', severityStyle[item.severity] || 'border-l-slate-300', item.read ? 'opacity-60' : '']">
                    <div class="flex justify-between gap-2">
                        <p class="font-bold text-gray-900 truncate">{{ item.title }}</p>
                        <span class="text-gray-400 shrink-0">{{ item.ago }}</span>
                    </div>
                    <p class="text-gray-600 line-clamp-2">{{ item.body }}</p>
                </button>
            </div>

            <Link :href="route('notifications.index')" @click="open = false" class="block text-center py-2.5 font-bold text-blue-600 border-t border-gray-100 hover:bg-gray-50">Ver todas y preferencias</Link>
        </div>

        <Teleport to="body">
            <div class="fixed bottom-4 right-4 z-[60] space-y-2 w-80 max-w-[calc(100vw-2rem)]">
                <button v-for="t in toasts" :key="t.key" @click="visit(t)"
                        :class="['w-full text-left bg-white rounded-xl shadow-lg border border-gray-100 border-l-4 px-4 py-3 text-xs', severityStyle[t.severity] || 'border-l-slate-300']">
                    <p class="font-bold text-gray-900">🔔 {{ t.title }}</p>
                    <p class="text-gray-600 line-clamp-2 mt-0.5">{{ t.body }}</p>
                </button>
            </div>
        </Teleport>
    </div>
</template>
