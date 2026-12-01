<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import RunDetail from '@/Components/Flows/RunDetail.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';

const props = defineProps({ runs: Object, filters: Object, flows: Array });

const f = reactive({ flow: props.filters.flow || '', status: props.filters.status || '', q: props.filters.q || '' });
const openRun = ref(null);

function apply() {
    router.get(route('flows.runs.index'), Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '')), { preserveState: true, preserveScroll: true });
}

const statusLabels = {
    running: ['En curso', 'bg-blue-100 text-blue-800'],
    waiting: ['Esperando', 'bg-amber-100 text-amber-800'],
    completed: ['Terminado', 'bg-emerald-100 text-emerald-800'],
    failed: ['Falló', 'bg-red-100 text-red-700'],
    cancelled: ['Cancelado', 'bg-slate-200 text-slate-700'],
};
const select = 'border border-gray-200 rounded-xl px-2.5 py-2 text-xs bg-white';
</script>

<template>
    <Head title="Historial de flujos" />
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-6xl mx-auto space-y-4 min-h-screen text-xs">
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">🧾 Historial de ejecuciones</h1>
                    <p class="text-gray-500 mt-0.5">Por qué pasos pasó cada conversación y dónde se detuvo.</p>
                </div>
                <Link :href="route('flows.index')" class="border border-gray-200 hover:bg-gray-50 font-bold px-3 py-2 rounded-xl">← Flujos</Link>
            </div>

            <form @submit.prevent="apply" class="flex flex-wrap gap-2">
                <select v-model="f.flow" @change="apply" :class="select">
                    <option value="">Todos los flujos</option>
                    <option v-for="fl in flows" :key="fl.id" :value="fl.id">{{ fl.name }}</option>
                </select>
                <select v-model="f.status" @change="apply" :class="select">
                    <option value="">Todos los estados</option>
                    <option v-for="(l, k) in statusLabels" :key="k" :value="k">{{ l[0] }}</option>
                </select>
                <input v-model="f.q" :class="select" placeholder="Cliente o número" />
                <button type="submit" class="px-3 py-2 rounded-xl bg-blue-600 text-white font-bold">Buscar</button>
            </form>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-2xs overflow-x-auto">
                <table class="w-full text-left">
                    <thead class="bg-gray-50 text-gray-500 uppercase tracking-wider">
                        <tr>
                            <th class="p-3">#</th>
                            <th class="p-3">Inicio</th>
                            <th class="p-3">Flujo</th>
                            <th class="p-3">Cliente</th>
                            <th class="p-3">Estado</th>
                            <th class="p-3">Pasos</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr v-if="!runs.data.length"><td colspan="6" class="p-6 text-center text-gray-500">Sin ejecuciones.</td></tr>
                        <tr v-for="r in runs.data" :key="r.id" @click="openRun = r.id" class="cursor-pointer hover:bg-gray-50 align-top">
                            <td class="p-3 text-gray-400">{{ r.id }}</td>
                            <td class="p-3 text-gray-500 whitespace-nowrap">{{ r.started_at }}</td>
                            <td class="p-3 font-bold text-gray-900">{{ r.flow.name }}<span v-if="r.version" class="text-gray-400 font-normal"> · v{{ r.version }}</span><span v-if="r.is_test" class="text-amber-600 font-normal"> · prueba</span></td>
                            <td class="p-3">{{ r.contact }}</td>
                            <td class="p-3">
                                <span :class="['px-2 py-0.5 rounded-md font-bold', statusLabels[r.status][1]]">{{ statusLabels[r.status][0] }}</span>
                                <p v-if="r.error" class="text-red-600 mt-1 max-w-xs">{{ r.error }}</p>
                                <p v-else-if="r.status === 'waiting'" class="text-gray-500 mt-1">hasta {{ r.wait_until }}</p>
                            </td>
                            <td class="p-3 text-gray-600">{{ r.steps_count }} · {{ r.messages_sent }} msj</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="runs.last_page > 1" class="flex justify-center gap-1">
                <template v-for="link in runs.links" :key="link.label">
                    <Link v-if="link.url" :href="link.url" preserve-scroll v-html="link.label"
                          :class="['px-3 py-1.5 rounded-lg', link.active ? 'bg-blue-600 text-white' : 'bg-white border border-gray-200']" />
                </template>
            </div>
        </div>

        <RunDetail v-if="openRun" :run-id="openRun" @close="openRun = null" />
    </AuthenticatedLayout>
</template>
