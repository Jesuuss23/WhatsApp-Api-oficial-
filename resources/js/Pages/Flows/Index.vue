<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({ flows: Array, legacyAutomations: Number });

const creating = ref(false);
const form = useForm({ name: '' });
const create = () => form.post(route('flows.store'));

const statusStyle = {
    active: ['Activo', 'bg-emerald-100 text-emerald-800'],
    paused: ['Pausado', 'bg-slate-200 text-slate-700'],
    draft: ['Borrador', 'bg-amber-100 text-amber-800'],
};

function toggle(f) {
    router.post(route('flows.toggle', f.id), {}, { preserveScroll: true });
}
function duplicate(f) {
    router.post(route('flows.duplicate', f.id));
}
function destroy(f) {
    if (confirm(`¿Eliminar el flujo «${f.name}» y su historial? No se puede deshacer.`)) {
        router.delete(route('flows.destroy', f.id), { preserveScroll: true });
    }
}
function importLegacy() {
    router.post(route('flows.import-automations'), {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Flujos" />
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-6xl mx-auto space-y-4 min-h-screen text-xs">
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">⚡ Flujos</h1>
                    <p class="text-gray-500 mt-0.5">Arma en un lienzo qué pasa cuando un cliente escribe, recibe una etiqueta, paga o deja de responder.</p>
                </div>
                <div class="flex gap-2">
                    <Link :href="route('flows.runs.index')" class="border border-gray-200 hover:bg-gray-50 font-bold px-3 py-2 rounded-xl">Historial de ejecuciones</Link>
                    <button @click="creating = true" class="bg-blue-600 hover:bg-blue-700 text-white font-bold px-4 py-2 rounded-xl">+ Nuevo flujo</button>
                </div>
            </div>

            <div v-if="legacyAutomations" class="bg-amber-50 border border-amber-200 rounded-2xl p-4 flex flex-wrap items-center justify-between gap-3">
                <p class="text-amber-900">Hay <b>{{ legacyAutomations }}</b> automatizaciones por pasos del sistema anterior. Conviértelas en flujos: se conserva en qué paso iba cada conversación.</p>
                <button @click="importLegacy" class="bg-amber-600 hover:bg-amber-700 text-white font-bold px-3 py-2 rounded-xl">Convertir ahora</button>
            </div>

            <form v-if="creating" @submit.prevent="create" class="bg-white p-4 rounded-2xl border border-gray-100 shadow-2xs flex flex-wrap gap-2 items-start">
                <div class="flex-1 min-w-[16rem]">
                    <input v-model="form.name" autofocus placeholder="Nombre del flujo, por ejemplo «Precios mayoristas»" class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs" />
                    <p v-if="form.errors.name" class="text-red-600 mt-1">{{ form.errors.name }}</p>
                </div>
                <button type="submit" :disabled="form.processing" class="bg-blue-600 text-white font-bold px-4 py-2 rounded-xl disabled:opacity-50">Crear y abrir el lienzo</button>
                <button type="button" @click="creating = false" class="px-3 py-2 font-bold text-gray-500">Cancelar</button>
            </form>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-2xs overflow-x-auto">
                <table class="w-full text-left">
                    <thead class="bg-gray-50 text-gray-500 uppercase tracking-wider">
                        <tr>
                            <th class="p-3">Flujo</th>
                            <th class="p-3">Disparador</th>
                            <th class="p-3">Estado</th>
                            <th class="p-3">Últimos 7 días</th>
                            <th class="p-3 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr v-if="!flows.length"><td colspan="5" class="p-8 text-center text-gray-500">Todavía no hay flujos. Crea el primero.</td></tr>
                        <tr v-for="f in flows" :key="f.id" class="align-top">
                            <td class="p-3">
                                <Link :href="route('flows.edit', f.id)" class="font-bold text-gray-900 hover:text-blue-700">{{ f.name }}</Link>
                                <p v-if="f.description" class="text-gray-500">{{ f.description }}</p>
                                <p class="text-gray-400">Editado {{ f.updated_at }}</p>
                            </td>
                            <td class="p-3 text-gray-700">{{ f.trigger || '—' }}</td>
                            <td class="p-3">
                                <span :class="['px-2 py-0.5 rounded-md font-bold', statusStyle[f.status][1]]">{{ statusStyle[f.status][0] }}</span>
                                <p v-if="f.version" class="text-gray-500 mt-1">v{{ f.version }}<span v-if="f.unpublished" class="text-amber-700"> · cambios sin publicar</span></p>
                            </td>
                            <td class="p-3 text-gray-700">
                                <Link :href="route('flows.runs.index', { flow: f.id })" class="hover:text-blue-700">
                                    {{ f.week_runs }} ejecuciones<span v-if="f.week_failed" class="text-red-600"> · {{ f.week_failed }} con error</span>
                                </Link>
                                <p v-if="f.active_runs" class="text-amber-700">{{ f.active_runs }} en curso</p>
                            </td>
                            <td class="p-3 text-right whitespace-nowrap space-x-2 font-bold">
                                <Link :href="route('flows.edit', f.id)" class="text-blue-600">Editar</Link>
                                <button v-if="f.version" @click="toggle(f)" class="text-gray-600">{{ f.status === 'active' ? 'Pausar' : 'Activar' }}</button>
                                <button @click="duplicate(f)" class="text-gray-600">Duplicar</button>
                                <button @click="destroy(f)" class="text-red-600">Eliminar</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
