<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { usePush } from '@/composables/usePush';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Bell, BellOff, BellRing, CheckCheck } from 'lucide-vue-next';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiPagination, UiSwitch, UiTabs } from '@/Components/ui';

const props = defineProps({
    notifications: Object,
    unreadOnly: Boolean,
    types: Array,
    muted: Array,
    sound: Boolean,
    pushDevices: Number,
});

const page = usePage();
const push = usePush();
const pushError = ref(null);

const form = useForm({ muted: [...props.muted], sound: props.sound });

const severityBadge = {
    critica: ['Crítica', 'danger'],
    alta: ['Alta', 'warning'],
    media: ['Media', 'info'],
    baja: ['Baja', 'neutral'],
};
const filter = ref(props.unreadOnly ? 'unread' : 'all');
const setFilter = (v) => router.get(route('notifications.index', v === 'unread' ? { unread: 1 } : {}), {}, { preserveScroll: true });

function toggleMute(key) {
    form.muted = form.muted.includes(key) ? form.muted.filter((k) => k !== key) : [...form.muted, key];
}

function save() {
    form.put(route('notifications.preferences'), { preserveScroll: true });
}

function open(n) {
    if (!n.read) router.post(route('notifications.read', n.id), {}, { preserveScroll: true, preserveState: true });
    if (n.url) router.visit(n.url);
}

function readAll() {
    router.post(route('notifications.read-all'), {}, { preserveScroll: true });
}

async function enablePush() {
    pushError.value = null;
    try {
        await push.subscribe(page.props.alerts?.vapid);
        router.reload({ only: ['pushDevices'] });
    } catch (e) {
        pushError.value = e.message;
    }
}

async function disablePush() {
    await push.unsubscribe();
    router.reload({ only: ['pushDevices'] });
}
</script>

<template>
    <AuthenticatedLayout title="Mis alertas">
        <PageHeader title="Mis alertas" description="Historial de los últimos 30 días y qué avisos quieres recibir.">
            <UiButton :icon="CheckCheck" @click="readAll">Marcar todo leído</UiButton>
        </PageHeader>

        <div class="grid gap-6 lg:grid-cols-3">
            <div class="lg:col-span-2">
                <UiCard flush>
                    <div class="border-b border-line p-3">
                        <UiTabs :model-value="filter" size="sm" :options="[{ value: 'all', label: 'Todas' }, { value: 'unread', label: 'Sin leer' }]" @update:model-value="setFilter" />
                    </div>
                    <ul v-if="notifications.data.length" class="divide-y divide-line">
                        <li v-for="n in notifications.data" :key="n.id">
                            <button type="button" :class="['flex w-full gap-3 px-5 py-4 text-left hover:bg-subtle', n.read && 'opacity-60']" @click="open(n)">
                                <span :class="['mt-1.5 h-2 w-2 shrink-0 rounded-full', n.read ? 'bg-transparent' : 'bg-primary']" />
                                <span class="min-w-0 flex-1">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-medium text-fg">{{ n.title }}</span>
                                        <UiBadge size="xs" :tone="(severityBadge[n.severity] || severityBadge.media)[1]">{{ (severityBadge[n.severity] || severityBadge.media)[0] }}</UiBadge>
                                    </span>
                                    <span class="mt-0.5 block text-sm text-fg-muted">{{ n.body }}</span>
                                </span>
                                <span class="shrink-0 text-xs text-fg-subtle">{{ n.ago }}</span>
                            </button>
                        </li>
                    </ul>
                    <UiEmpty v-else :icon="Bell" title="No hay alertas" />
                    <div class="border-t border-line px-4"><UiPagination :links="notifications.links" /></div>
                </UiCard>
            </div>

            <div class="space-y-6">
                <UiCard title="Notificaciones en este equipo">
                    <div class="space-y-3 text-sm">
                        <p v-if="!push.supported" class="text-fg-muted">Este navegador no permite notificaciones push. En iPhone, primero agrega el panel a la pantalla de inicio.</p>
                        <template v-else-if="push.subscribed.value">
                            <p class="flex items-center gap-2 font-medium text-success"><BellRing class="h-4 w-4" /> Activadas</p>
                            <UiButton size="sm" variant="danger-soft" :icon="BellOff" @click="disablePush">Desactivar en este equipo</UiButton>
                        </template>
                        <template v-else>
                            <p class="text-fg-muted">Te avisa aunque la pestaña esté cerrada o el celular bloqueado.</p>
                            <UiButton variant="primary" :icon="BellRing" @click="enablePush">Activar notificaciones</UiButton>
                        </template>
                        <p v-if="pushError" class="text-xs text-danger">{{ pushError }}</p>
                        <p class="text-xs text-fg-subtle">Equipos activos con tu usuario: {{ pushDevices }}</p>
                    </div>
                </UiCard>

                <UiCard title="Qué alertas quiero recibir" description="Solo te llegan las que corresponden a tu rol.">
                    <form id="prefs" class="space-y-4" @submit.prevent="save">
                        <UiSwitch v-model="form.sound" label="Sonido al llegar una alerta" />
                        <div class="space-y-1">
                            <label v-for="t in types" :key="t.key" class="flex cursor-pointer items-center justify-between gap-2 rounded-lg px-2 py-1.5 hover:bg-subtle">
                                <span class="flex items-center gap-2 text-sm text-fg">
                                    <input type="checkbox" class="ui-checkbox" :checked="!form.muted.includes(t.key)" @change="toggleMute(t.key)" />
                                    {{ t.label }}
                                </span>
                                <UiBadge v-if="t.severity === 'critica'" tone="danger" size="xs">crítica</UiBadge>
                            </label>
                        </div>
                    </form>
                    <template #footer>
                        <UiButton type="submit" form="prefs" variant="primary" :loading="form.processing">Guardar preferencias</UiButton>
                    </template>
                </UiCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
