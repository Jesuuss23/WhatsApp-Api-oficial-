<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { usePush } from '@/composables/usePush';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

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
    critica: ['Crítica', 'bg-red-100 text-red-700'],
    alta: ['Alta', 'bg-orange-100 text-orange-700'],
    media: ['Media', 'bg-blue-100 text-blue-700'],
    baja: ['Baja', 'bg-slate-100 text-slate-600'],
};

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
    <Head title="Alertas" />
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-6xl mx-auto grid grid-cols-1 lg:grid-cols-3 gap-4 min-h-screen text-xs">
            <div class="lg:col-span-2 space-y-3">
                <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 class="text-xl font-bold text-gray-900">🔔 Mis alertas</h1>
                        <p class="text-gray-500 mt-0.5">Se guardan 30 días.</p>
                    </div>
                    <div class="flex gap-2 font-bold">
                        <Link :href="route('notifications.index')" :class="['px-3 py-1.5 rounded-xl', !unreadOnly ? 'bg-blue-600 text-white' : 'border border-gray-200']">Todas</Link>
                        <Link :href="route('notifications.index', { unread: 1 })" :class="['px-3 py-1.5 rounded-xl', unreadOnly ? 'bg-blue-600 text-white' : 'border border-gray-200']">Sin leer</Link>
                        <button @click="readAll" class="px-3 py-1.5 rounded-xl border border-gray-200 hover:bg-gray-50">Marcar todo leído</button>
                    </div>
                </div>

                <div class="bg-white rounded-2xl border border-gray-100 shadow-2xs divide-y divide-gray-100">
                    <p v-if="!notifications.data.length" class="p-6 text-center text-gray-500">No hay alertas.</p>
                    <button v-for="n in notifications.data" :key="n.id" @click="open(n)"
                            :class="['w-full text-left p-4 flex gap-3 hover:bg-gray-50', n.read ? 'opacity-60' : '']">
                        <span :class="['mt-1 h-2 w-2 rounded-full shrink-0', n.read ? 'bg-transparent' : 'bg-blue-600']"></span>
                        <div class="flex-1 min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="font-bold text-gray-900">{{ n.title }}</p>
                                <span :class="['px-1.5 py-0.5 rounded-md font-bold', (severityBadge[n.severity] || severityBadge.media)[1]]">{{ (severityBadge[n.severity] || severityBadge.media)[0] }}</span>
                            </div>
                            <p class="text-gray-600 mt-0.5">{{ n.body }}</p>
                        </div>
                        <span class="text-gray-400 shrink-0">{{ n.ago }}</span>
                    </button>
                </div>

                <div v-if="notifications.last_page > 1" class="flex justify-center gap-1">
                    <template v-for="link in notifications.links" :key="link.label">
                        <Link v-if="link.url" :href="link.url" preserve-scroll v-html="link.label"
                              :class="['px-3 py-1.5 rounded-lg', link.active ? 'bg-blue-600 text-white' : 'bg-white border border-gray-200']" />
                    </template>
                </div>
            </div>

            <div class="space-y-4">
                <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs space-y-2">
                    <p class="font-bold text-gray-900">Notificaciones en este equipo</p>
                    <template v-if="!push.supported">
                        <p class="text-gray-500">Este navegador no permite notificaciones push. En iPhone, primero agrega el panel a la pantalla de inicio.</p>
                    </template>
                    <template v-else-if="push.subscribed.value">
                        <p class="text-emerald-700 font-bold">✓ Activadas</p>
                        <button @click="disablePush" class="text-red-600 font-bold">Desactivar en este equipo</button>
                    </template>
                    <template v-else>
                        <p class="text-gray-500">Te avisa aunque la pestaña esté cerrada o el celular bloqueado.</p>
                        <button @click="enablePush" class="bg-blue-600 hover:bg-blue-700 text-white font-bold px-4 py-2 rounded-xl">Activar notificaciones</button>
                    </template>
                    <p v-if="pushError" class="text-red-600">{{ pushError }}</p>
                    <p class="text-gray-400">Equipos activos con tu usuario: {{ pushDevices }}</p>
                </div>

                <form @submit.prevent="save" class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs space-y-3">
                    <p class="font-bold text-gray-900">Qué alertas quiero recibir</p>
                    <label class="flex items-center gap-2 font-bold text-gray-800">
                        <input type="checkbox" v-model="form.sound" class="rounded h-4 w-4 text-blue-600" /> Sonido al llegar una alerta
                    </label>
                    <p class="text-gray-500">Desmarca las que no quieras recibir. Solo te llegan las que corresponden a tu rol.</p>
                    <div class="space-y-1.5">
                        <label v-for="t in types" :key="t.key" class="flex items-center justify-between gap-2 p-2 rounded-xl border border-gray-100">
                            <span class="flex items-center gap-2">
                                <input type="checkbox" :checked="!form.muted.includes(t.key)" @change="toggleMute(t.key)" class="rounded h-4 w-4 text-blue-600" />
                                {{ t.label }}
                            </span>
                            <span v-if="t.severity === 'critica'" class="text-red-600 font-bold">crítica</span>
                        </label>
                    </div>
                    <button type="submit" :disabled="form.processing" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold px-4 py-2 rounded-xl disabled:opacity-50">Guardar preferencias</button>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
