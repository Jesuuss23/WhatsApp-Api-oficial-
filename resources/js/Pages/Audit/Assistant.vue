<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { ClipboardCheck, Loader2, Mic, MessageSquarePlus, Send, Square, Wrench } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiButton, UiCard, UiInput, UiSelect } from '@/Components/ui';
import { relative } from '@/lib/format';

/** Reportes → Auditoría: el jefe pregunta y el asistente responde con los datos del equipo. */
const props = defineProps({
    thread: { type: String, required: true },
    messages: { type: Array, default: () => [] },
    threads: { type: Array, default: () => [] },
    operators: { type: Array, default: () => [] },
    defaults: { type: Object, required: true },
    ready: { type: Boolean, default: false },
    canDictate: { type: Boolean, default: false },
});

const list = ref([...props.messages]);
const ctx = reactive({ from: props.defaults.from, to: props.defaults.to, user_id: '' });
const question = ref('');
const asking = ref(false);
const error = ref('');
const scroller = ref(null);

const operatorOptions = computed(() => [{ value: '', label: 'Todo el equipo' }, ...props.operators.map((o) => ({ value: o.id, label: o.name }))]);

const suggestions = [
    '¿Cómo le fue al equipo esta semana?',
    '¿Qué reclamos se repitieron este mes y quién los atendió?',
    '¿Quién tiene el peor tiempo de primera respuesta esta semana y por qué?',
    '¿Qué está pendiente ahora mismo?',
    'Compara a los operadores en ventas y clientes molestos de la semana pasada.',
];

const toolLabels = {
    metricas_operadores: 'métricas',
    resumenes_diarios: 'resúmenes de chats',
    motivos_frecuentes: 'motivos',
    resumenes_llamadas: 'llamadas',
    pendientes: 'pendientes',
    informes_periodo: 'informes',
};

function scrollDown() {
    nextTick(() => scroller.value && (scroller.value.scrollTop = scroller.value.scrollHeight));
}
onMounted(scrollDown);

/** Texto de la IA: se escapa y solo se permite **negrita**. */
function format(text) {
    const esc = String(text ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    return esc.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
}

async function ask(text) {
    const q = (text ?? question.value).trim();
    if (!q || asking.value) return;
    error.value = '';
    asking.value = true;
    const pending = { id: 'p' + Date.now(), question: q, answer: null, pending: true, tools: [] };
    list.value.push(pending);
    question.value = '';
    scrollDown();
    try {
        const { data } = await axios.post(route('audit.ask'), {
            question: q,
            thread: props.thread,
            from: ctx.from || null,
            to: ctx.to || null,
            user_id: ctx.user_id || null,
        });
        Object.assign(pending, data, { pending: false });
    } catch (e) {
        list.value = list.value.filter((m) => m !== pending);
        question.value = q;
        error.value = e.response?.data?.message || 'No se pudo enviar la pregunta.';
    } finally {
        asking.value = false;
        scrollDown();
    }
}

function newThread() {
    router.get(route('audit.index'), { thread: crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) });
}

// Dictado: se graba mientras el botón está activo y se transcribe al soltar.
const recording = ref(false);
const transcribing = ref(false);
let recorder = null;
let chunks = [];

async function toggleMic() {
    if (recording.value) {
        recorder?.stop();
        return;
    }
    error.value = '';
    try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        recorder = new MediaRecorder(stream);
        chunks = [];
        recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data);
        recorder.onstop = async () => {
            stream.getTracks().forEach((t) => t.stop());
            recording.value = false;
            const blob = new Blob(chunks, { type: recorder.mimeType || 'audio/webm' });
            if (blob.size < 2000) return;
            transcribing.value = true;
            try {
                const form = new FormData();
                form.append('audio', blob, 'pregunta.' + (blob.type.includes('mp4') ? 'mp4' : 'webm'));
                const { data } = await axios.post(route('audit.transcribe'), form);
                question.value = (question.value ? question.value + ' ' : '') + data.text;
            } catch (e) {
                error.value = e.response?.data?.message || 'No se pudo transcribir el audio.';
            } finally {
                transcribing.value = false;
            }
        };
        recorder.start();
        recording.value = true;
    } catch {
        error.value = 'No se pudo usar el micrófono. Revisa el permiso del navegador.';
    }
}

function onKey(e) {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        ask();
    }
}
</script>

<template>
    <AuthenticatedLayout title="Auditoría">
        <PageHeader title="Auditoría" description="Pregunta por el desempeño del equipo. El asistente responde con los resúmenes diarios, las métricas por operador y las llamadas.">
            <UiButton :icon="MessageSquarePlus" @click="newThread">Nueva conversación</UiButton>
        </PageHeader>

        <UiAlert v-if="!ready" tone="warning" class="mb-4">Configura el proveedor y la llave en Ajustes de IA para usar el asistente.</UiAlert>

        <div class="grid gap-4 lg:grid-cols-[16rem_1fr]">
            <aside class="hidden lg:block">
                <UiCard title="Conversaciones" :padded="false">
                    <p v-if="!threads.length" class="px-5 py-4 text-sm text-fg-subtle">Todavía no hay preguntas.</p>
                    <ul v-else class="divide-y divide-line">
                        <li v-for="t in threads" :key="t.thread">
                            <button type="button" :class="['block w-full px-4 py-3 text-left hover:bg-subtle', t.thread === thread && 'bg-primary-soft/50']"
                                @click="router.get(route('audit.index'), { thread: t.thread })">
                                <span class="block truncate text-sm font-medium text-fg">{{ t.title }}</span>
                                <span class="text-2xs text-fg-subtle">{{ t.total }} pregunta(s) · {{ relative(t.last_at) }}</span>
                            </button>
                        </li>
                    </ul>
                </UiCard>
            </aside>

            <UiCard :padded="false" class="flex min-h-[32rem] flex-col">
                <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
                    <span class="text-xs text-fg-subtle">Contexto:</span>
                    <UiInput v-model="ctx.from" type="date" size="sm" class="w-36" aria-label="Desde" />
                    <UiInput v-model="ctx.to" type="date" size="sm" class="w-36" aria-label="Hasta" />
                    <UiSelect v-model="ctx.user_id" :options="operatorOptions" size="sm" />
                </div>

                <div ref="scroller" class="max-h-[60vh] min-h-0 flex-1 space-y-5 overflow-y-auto px-4 py-5">
                    <div v-if="!list.length" class="mx-auto max-w-xl py-6 text-center">
                        <span class="mx-auto inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-primary-soft text-primary"><ClipboardCheck class="h-6 w-6" /></span>
                        <p class="mt-3 font-semibold text-fg">¿Qué quieres revisar?</p>
                        <p class="mt-1 text-sm text-fg-muted">Prueba con una de estas preguntas o escribe la tuya.</p>
                        <div class="mt-4 flex flex-wrap justify-center gap-2">
                            <button v-for="s in suggestions" :key="s" type="button" :disabled="!ready"
                                class="rounded-full border border-line px-3 py-1.5 text-sm text-fg hover:bg-subtle disabled:opacity-50" @click="ask(s)">{{ s }}</button>
                        </div>
                    </div>

                    <div v-for="m in list" :key="m.id" class="space-y-2">
                        <div class="flex justify-end">
                            <p class="max-w-[85%] whitespace-pre-line rounded-2xl rounded-br-md bg-primary px-4 py-2 text-sm text-primary-fg">{{ m.question }}</p>
                        </div>
                        <div class="flex">
                            <div class="max-w-[90%] rounded-2xl rounded-bl-md border border-line bg-surface px-4 py-3 text-sm text-fg">
                                <p v-if="m.pending" class="flex items-center gap-2 text-fg-muted"><Loader2 class="h-4 w-4 animate-spin" /> Revisando los datos…</p>
                                <p v-else class="whitespace-pre-line" :class="m.status !== 'ok' && 'text-danger'" v-html="format(m.answer)" />
                                <p v-if="m.tools?.length" class="mt-2 flex flex-wrap items-center gap-1 text-2xs text-fg-subtle">
                                    <Wrench class="h-3 w-3" /> Consultó: {{ m.tools.map((t) => toolLabels[t] || t).join(', ') }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <form class="border-t border-line p-3" @submit.prevent="ask()">
                    <p v-if="error" class="mb-2 text-xs text-danger">{{ error }}</p>
                    <div class="flex items-end gap-2">
                        <textarea v-model="question" rows="2" :disabled="!ready" placeholder="Por ejemplo: ¿cómo le fue a Carlos esta semana y qué reclamos se repitieron?"
                            class="ui-input min-h-[2.75rem] flex-1 resize-none" @keydown="onKey" />
                        <UiButton v-if="canDictate" type="button" :variant="recording ? 'danger' : 'soft'" icon-only :icon="recording ? Square : Mic"
                            :loading="transcribing" :disabled="!ready" :aria-label="recording ? 'Detener dictado' : 'Dictar pregunta'"
                            :title="recording ? 'Detener y transcribir' : 'Dictar la pregunta'" @click="toggleMic" />
                        <UiButton type="submit" variant="primary" icon-only :icon="Send" :loading="asking" :disabled="!ready || !question.trim()" aria-label="Preguntar" />
                    </div>
                    <p class="mt-1 text-2xs text-fg-subtle">Enter para enviar, Shift+Enter para otra línea. Solo lee datos de la línea oficial; no cambia nada.</p>
                </form>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
