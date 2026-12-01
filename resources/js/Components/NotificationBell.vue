<script setup>
import axios from 'axios';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import echo from '@/echo';
import { usePush } from '@/composables/usePush';
import { Bell, BellRing } from 'lucide-vue-next';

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
    critica: 'border-l-danger bg-danger-soft/60',
    alta: 'border-l-warning bg-warning-soft/40',
    media: 'border-l-info',
    baja: 'border-l-line-strong',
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
        <button type="button" class="relative inline-flex h-9 w-9 items-center justify-center rounded-lg text-fg-muted hover:bg-subtle hover:text-fg" :aria-label="`Alertas (${unread} sin leer)`" @click="toggle">
            <Bell class="h-5 w-5" />
            <span v-if="unread > 0" class="absolute right-0.5 top-0.5 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-danger px-1 text-[10px] font-semibold text-danger-fg ring-2 ring-surface">{{ unread > 99 ? '99+' : unread }}</span>
        </button>

        <div v-if="open" class="fixed inset-0 z-40" @click="open = false"></div>
        <div v-if="open" class="absolute right-0 z-50 mt-2 w-[22rem] max-w-[calc(100vw-1.5rem)] overflow-hidden rounded-xl border border-line bg-surface text-sm shadow-pop">
            <div class="flex items-center justify-between border-b border-line px-4 py-3">
                <p class="font-semibold text-fg">Alertas</p>
                <button v-if="unread" type="button" class="text-xs font-medium text-primary hover:underline" @click="readAll">Marcar todo leído</button>
            </div>

            <div v-if="push.supported && !push.subscribed.value" class="border-b border-line bg-info-soft px-4 py-2.5 text-xs">
                <button type="button" class="font-semibold text-info underline" @click="enablePush">Activar notificaciones en este equipo</button>
                <p class="text-fg-muted">Te avisa aunque la pestaña esté cerrada.</p>
                <p v-if="pushError" class="mt-1 text-danger">{{ pushError }}</p>
            </div>

            <div class="max-h-96 divide-y divide-line overflow-y-auto">
                <p v-if="loaded && !items.length" class="p-6 text-center text-fg-subtle">Sin alertas por ahora.</p>
                <p v-if="!loaded" class="p-6 text-center text-fg-subtle">Cargando…</p>
                <button
                    v-for="item in items"
                    :key="item.id"
                    type="button"
                    :class="['w-full border-l-4 px-4 py-2.5 text-left hover:bg-subtle', severityStyle[item.severity] || 'border-l-line-strong', item.read ? 'opacity-60' : '']"
                    @click="visit(item)"
                >
                    <div class="flex justify-between gap-2">
                        <p class="truncate font-medium text-fg">{{ item.title }}</p>
                        <span class="shrink-0 text-xs text-fg-subtle">{{ item.ago }}</span>
                    </div>
                    <p class="line-clamp-2 text-xs text-fg-muted">{{ item.body }}</p>
                </button>
            </div>

            <Link :href="route('notifications.index')" class="block border-t border-line py-2.5 text-center text-xs font-medium text-primary hover:bg-subtle" @click="open = false">Ver todas y preferencias</Link>
        </div>

        <Teleport to="body">
            <div class="fixed bottom-20 right-4 z-[85] w-80 max-w-[calc(100vw-2rem)] space-y-2 lg:bottom-4">
                <button
                    v-for="t in toasts"
                    :key="t.key"
                    type="button"
                    :class="['w-full rounded-xl border border-l-4 border-line bg-surface px-4 py-3 text-left text-sm shadow-pop', severityStyle[t.severity] || 'border-l-line-strong']"
                    @click="visit(t)"
                >
                    <p class="flex items-center gap-1.5 font-semibold text-fg"><BellRing class="h-4 w-4 text-primary" />{{ t.title }}</p>
                    <p class="mt-0.5 line-clamp-2 text-xs text-fg-muted">{{ t.body }}</p>
                </button>
            </div>
        </Teleport>
    </div>
</template>
