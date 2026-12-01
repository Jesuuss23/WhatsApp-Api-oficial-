<script setup>
import axios from 'axios';
import { Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { MessageCircle, Route, X } from 'lucide-vue-next';
import UiBadge from '@/Components/ui/UiBadge.vue';
import UiButton from '@/Components/ui/UiButton.vue';

const props = defineProps({ runId: Number, showFlowLink: { type: Boolean, default: true } });
const emit = defineEmits(['close']);

const run = ref(null);
const error = ref(null);
let timer = null;

const statusLabels = {
    running: ['En curso', 'info'],
    waiting: ['Esperando', 'warning'],
    completed: ['Terminado', 'success'],
    failed: ['Falló', 'danger'],
    cancelled: ['Cancelado', 'neutral'],
};
const stepStyle = { ok: 'bg-success', waiting: 'bg-warning', error: 'bg-danger' };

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
    <Teleport to="body">
        <div class="fixed inset-0 z-[70] flex justify-end bg-overlay/40" @click.self="emit('close')">
            <div class="h-full w-full max-w-md overflow-y-auto border-l border-line bg-surface text-sm shadow-pop">
                <div class="sticky top-0 z-10 flex items-start justify-between gap-3 border-b border-line bg-surface px-5 py-4">
                    <div v-if="run">
                        <p class="font-semibold text-fg">Ejecución #{{ run.id }} <UiBadge v-if="run.is_test" tone="warning" size="xs">prueba</UiBadge></p>
                        <p class="text-xs text-fg-subtle">{{ run.flow.name }}<span v-if="run.version"> · v{{ run.version }}</span> · {{ run.contact }}</p>
                    </div>
                    <p v-else class="text-fg-subtle">Cargando…</p>
                    <UiButton size="sm" variant="ghost" icon-only :icon="X" aria-label="Cerrar" @click="emit('close')" />
                </div>

                <div v-if="error" class="p-5 text-danger">{{ error }}</div>

                <div v-if="run" class="space-y-4 p-5">
                    <div class="flex flex-wrap items-center gap-2">
                        <UiBadge :tone="(statusLabels[run.status] || [])[1] || 'neutral'" dot>{{ (statusLabels[run.status] || [run.status])[0] }}</UiBadge>
                        <span class="text-xs text-fg-subtle">{{ run.started_at }} · {{ run.steps_count }} pasos · {{ run.messages_sent }} mensajes</span>
                    </div>
                    <p v-if="run.status === 'waiting' && run.wait_until" class="rounded-lg bg-warning-soft p-3 text-xs text-fg-muted">Continúa el {{ run.wait_until }} o cuando el cliente responda.</p>
                    <p v-if="run.error" class="rounded-lg bg-danger-soft p-3 text-xs text-danger">{{ run.error }}</p>

                    <ol class="relative ml-2 space-y-3 border-l-2 border-line">
                        <li v-for="s in run.steps" :key="s.id" class="ml-4">
                            <span :class="['absolute -left-[7px] mt-1 h-3 w-3 rounded-full ring-2 ring-surface', stepStyle[s.status] || 'bg-line-strong']"></span>
                            <div class="flex justify-between gap-2">
                                <p class="font-medium text-fg">{{ s.label }}</p>
                                <span class="shrink-0 text-xs text-fg-subtle">{{ s.at }}</span>
                            </div>
                            <p v-if="s.output && s.output !== 'next'" class="text-xs text-info">→ salida «{{ s.output }}»</p>
                            <p v-if="s.detail" :class="['text-xs', s.status === 'error' ? 'text-danger' : 'text-fg-muted']">{{ s.detail }}</p>
                        </li>
                    </ol>

                    <div v-if="run.variables && Object.keys(run.variables).length" class="rounded-lg bg-subtle p-3">
                        <p class="mb-1 text-xs font-semibold text-fg">Variables</p>
                        <pre class="whitespace-pre-wrap break-all font-mono text-[11px] text-fg-muted">{{ JSON.stringify(run.variables, null, 2) }}</pre>
                    </div>

                    <div class="flex flex-wrap gap-2 border-t border-line pt-3">
                        <UiButton v-if="showFlowLink" size="sm" :icon="Route" :href="route('flows.edit', { flow: run.flow.id, run: run.id })">Ver ruta en el lienzo</UiButton>
                        <UiButton size="sm" :icon="MessageCircle" :href="route('chat.show', run.conversation_id)">Abrir chat</UiButton>
                        <UiButton v-if="active" size="sm" variant="danger-soft" @click="cancel">Cancelar</UiButton>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>
