<script setup>
import axios from 'axios';
import { Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({ runId: Number, showFlowLink: { type: Boolean, default: true } });
const emit = defineEmits(['close']);

const run = ref(null);
const error = ref(null);
let timer = null;

const statusLabels = {
    running: ['En curso', 'bg-blue-100 text-blue-800'],
    waiting: ['Esperando', 'bg-amber-100 text-amber-800'],
    completed: ['Terminado', 'bg-emerald-100 text-emerald-800'],
    failed: ['Falló', 'bg-red-100 text-red-700'],
    cancelled: ['Cancelado', 'bg-slate-200 text-slate-700'],
};
const stepStyle = { ok: 'bg-emerald-500', waiting: 'bg-amber-400', error: 'bg-red-500' };

async function load() {
    clearTimeout(timer);
    try {
        const { data } = await axios.get(route('flows.runs.show', props.runId));
        run.value = data;
        error.value = null;
        // Mientras corre se actualiza solo.
        if (data.status === 'running') timer = setTimeout(load, 1500);
    } catch (e) {
        error.value = 'No se pudo cargar la ejecución.';
    }
}

watch(() => props.runId, (id) => { run.value = null; if (id) load(); }, { immediate: true });
onBeforeUnmount(() => clearTimeout(timer));

const active = computed(() => run.value && ['running', 'waiting'].includes(run.value.status));

function cancel() {
    router.post(route('flows.runs.cancel', run.value.id), {}, { preserveScroll: true, preserveState: true, onSuccess: load });
}
</script>

<template>
    <div class="fixed inset-0 z-50 bg-black/40 flex justify-end" @click.self="emit('close')">
        <div class="w-full max-w-md h-full bg-white shadow-xl overflow-y-auto text-xs">
            <div class="sticky top-0 bg-white border-b border-gray-100 px-5 py-4 flex items-start justify-between gap-3">
                <div v-if="run">
                    <p class="font-bold text-gray-900 text-sm">Ejecución #{{ run.id }} <span v-if="run.is_test" class="text-amber-600">(prueba)</span></p>
                    <p class="text-gray-500">{{ run.flow.name }}<span v-if="run.version"> · v{{ run.version }}</span> · {{ run.contact }}</p>
                </div>
                <p v-else class="text-gray-500">Cargando…</p>
                <button @click="emit('close')" class="text-gray-400 hover:text-gray-700 text-lg leading-none">✕</button>
            </div>

            <div v-if="error" class="p-5 text-red-600">{{ error }}</div>

            <div v-if="run" class="p-5 space-y-4">
                <div class="flex flex-wrap items-center gap-2">
                    <span :class="['px-2 py-0.5 rounded-md font-bold', (statusLabels[run.status] || [])[1]]">{{ (statusLabels[run.status] || [run.status])[0] }}</span>
                    <span class="text-gray-500">{{ run.started_at }} · {{ run.steps_count }} pasos · {{ run.messages_sent }} mensajes</span>
                </div>
                <p v-if="run.status === 'waiting' && run.wait_until" class="text-amber-800 bg-amber-50 rounded-xl p-3">Continúa el {{ run.wait_until }} o cuando el cliente responda.</p>
                <p v-if="run.error" class="text-red-700 bg-red-50 rounded-xl p-3">{{ run.error }}</p>

                <ol class="relative border-l-2 border-gray-100 ml-2 space-y-3">
                    <li v-for="s in run.steps" :key="s.id" class="ml-4">
                        <span :class="['absolute -left-[7px] mt-1 h-3 w-3 rounded-full ring-2 ring-white', stepStyle[s.status] || 'bg-gray-300']"></span>
                        <div class="flex justify-between gap-2">
                            <p class="font-bold text-gray-900">{{ s.label }}</p>
                            <span class="text-gray-400 shrink-0">{{ s.at }}</span>
                        </div>
                        <p v-if="s.output && s.output !== 'next'" class="text-blue-700">→ salida «{{ s.output }}»</p>
                        <p v-if="s.detail" :class="s.status === 'error' ? 'text-red-600' : 'text-gray-600'">{{ s.detail }}</p>
                    </li>
                </ol>

                <div v-if="run.variables && Object.keys(run.variables).length" class="bg-gray-50 rounded-xl p-3">
                    <p class="font-bold text-gray-700 mb-1">Variables</p>
                    <pre class="whitespace-pre-wrap break-all text-[11px] text-gray-700">{{ JSON.stringify(run.variables, null, 2) }}</pre>
                </div>

                <div class="flex flex-wrap gap-2 pt-2 border-t border-gray-100">
                    <Link v-if="showFlowLink" :href="route('flows.edit', { flow: run.flow.id, run: run.id })" class="px-3 py-2 rounded-xl border border-gray-200 font-bold hover:bg-gray-50">Ver ruta en el lienzo</Link>
                    <Link :href="route('chat.show', run.conversation_id)" class="px-3 py-2 rounded-xl border border-gray-200 font-bold hover:bg-gray-50">Abrir chat</Link>
                    <button v-if="active" @click="cancel" class="px-3 py-2 rounded-xl bg-red-50 text-red-700 font-bold">Cancelar</button>
                </div>
            </div>
        </div>
    </div>
</template>
