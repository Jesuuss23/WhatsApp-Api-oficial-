<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { CheckCircle2, Circle, CircleDot, FileText, Loader2, Plus, RefreshCw, Send, Square, Trash2, Wrench, XCircle } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiInput, UiSelect, UiTextarea } from '@/Components/ui';
import { money } from '@/lib/format';
import VoiceRoom from '@/Components/Audit/VoiceRoom.vue';

/** Una sesión de auditoría: métricas de los operadores, asistente, apuntes, grabación y, al cerrar, el acta. */
const props = defineProps({
    audit: { type: Object, required: true },
    participants: { type: Array, default: () => [] },
    previous: { type: Array, default: () => [] },
    commitments: { type: Array, default: () => [] },
    questions: { type: Array, default: () => [] },
    canRecord: { type: Boolean, default: false },
    ready: { type: Boolean, default: false },
    statuses: { type: Object, required: true },
    voice: { type: Object, default: () => ({ configured: false }) },
});

const open = computed(() => props.audit.status === 'open');
const mins = (s) => (s === null || s === undefined ? '—' : s < 60 ? `${s} s` : `${Math.round(s / 60)} min`);

// Asistente dentro de la sesión.
const chat = ref([...props.questions]);
const question = ref('');
const asking = ref(false);
const scroller = ref(null);
const scrollDown = () => nextTick(() => scroller.value && (scroller.value.scrollTop = scroller.value.scrollHeight));
const format = (t) => String(t ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');

// Respuestas que llegan desde la sala de voz (pregunta hablada o de otro supervisor).
const room = ref(null);
function onRoomAnswer(item) {
    const pending = chat.value.find((m) => m.pending && m.question === item.question);
    const existing = chat.value.find((m) => m.id === item.id);
    if (existing) Object.assign(existing, item, { pending: false });
    else if (pending) Object.assign(pending, item, { pending: false });
    else chat.value.push({ ...item, pending: false });
    scrollDown();
}
function onRoomAsking(text) {
    chat.value.push({ id: 'p' + Date.now(), question: text, pending: true, tools: [] });
    scrollDown();
}
function copyRoomLink() {
    navigator.clipboard?.writeText(props.voice.room_url);
}

async function ask() {
    const q = question.value.trim();
    if (!q || asking.value) return;
    asking.value = true;
    const pending = { id: 'p' + Date.now(), question: q, pending: true, tools: [] };
    chat.value.push(pending);
    question.value = '';
    scrollDown();
    try {
        const { data } = await axios.post(route('audit.ask'), { question: q, thread: props.audit.thread, audit_id: props.audit.id });
        const dup = chat.value.find((m) => m !== pending && m.id === data.id);
        if (dup) chat.value = chat.value.filter((m) => m !== pending);
        else Object.assign(pending, data, { pending: false });
    } catch {
        Object.assign(pending, { pending: false, status: 'error', answer: 'No se pudo enviar la pregunta.' });
    } finally {
        asking.value = false;
        scrollDown();
    }
}

// Apuntes con guardado automático.
const notes = ref(props.audit.notes ?? '');
const notesState = ref('');
let timer = null;
watch(notes, () => {
    if (!open.value) return;
    notesState.value = 'Guardando…';
    clearTimeout(timer);
    timer = setTimeout(async () => {
        await axios.put(route('audits.notes', props.audit.id), { notes: notes.value });
        notesState.value = 'Guardado';
    }, 800);
});

// Grabación de la reunión: audio liviano (16 kbps) para que una hora quepa en el límite de Whisper.
const recording = ref(false);
const seconds = ref(0);
let recorder = null;
let chunks = [];
let tick = null;
let audioBlob = null;

async function startRecording() {
    if (!confirm('Se grabará el audio de la reunión para transcribirlo y armar el acta. Avisa a todos los participantes. El audio se borra después de transcribirlo.')) return;
    // En la sala de voz se graba la mezcla de todos; si no, solo este micrófono.
    const roomStream = room.value?.connected ? room.value.recordingStream() : null;
    const stream = roomStream || (await navigator.mediaDevices.getUserMedia({ audio: true }));
    recorder = new MediaRecorder(stream, { audioBitsPerSecond: 16000 });
    chunks = [];
    recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data);
    recorder.onstop = () => {
        if (roomStream) room.value?.stopRecordingStream();
        else stream.getTracks().forEach((t) => t.stop());
        audioBlob = new Blob(chunks, { type: recorder.mimeType || 'audio/webm' });
    };
    recorder.start(10000);
    recording.value = true;
    seconds.value = 0;
    tick = setInterval(() => seconds.value++, 1000);
}

function stopRecording() {
    return new Promise((resolve) => {
        if (!recorder || recorder.state === 'inactive') return resolve();
        recorder.addEventListener('stop', () => setTimeout(resolve, 50), { once: true });
        recorder.stop();
        recording.value = false;
        clearInterval(tick);
    });
}
onBeforeUnmount(() => {
    clearInterval(tick);
    if (recorder && recorder.state !== 'inactive') recorder.stop();
});
const clock = computed(() => `${String(Math.floor(seconds.value / 60)).padStart(2, '0')}:${String(seconds.value % 60).padStart(2, '0')}`);

const closing = ref(false);
async function close() {
    if (!confirm('¿Cerrar la auditoría? Se generará el acta con los compromisos.')) return;
    closing.value = true;
    await stopRecording();
    const form = new FormData();
    form.append('notes', notes.value || '');
    if (audioBlob && audioBlob.size > 2000) {
        form.append('audio', audioBlob, 'reunion.' + (audioBlob.type.includes('mp4') ? 'mp4' : 'webm'));
        form.append('recording_seconds', String(seconds.value));
    }
    router.post(route('audits.close', props.audit.id), form, { forceFormData: true, onFinish: () => (closing.value = false) });
}

// Compromisos.
const list = ref([...props.commitments]);
const prev = ref([...props.previous]);
const draft = ref({ description: '', user_id: '', due_date: '' });
const userOptions = computed(() => [{ value: '', label: 'Todo el equipo' }, ...props.participants.map((p) => ({ value: p.id, label: p.name }))]);

async function addCommitment() {
    if (!draft.value.description.trim()) return;
    const { data } = await axios.post(route('audits.commitments.store', props.audit.id), {
        description: draft.value.description, user_id: draft.value.user_id || null, due_date: draft.value.due_date || null,
    });
    list.value.push(data);
    draft.value = { description: '', user_id: '', due_date: '' };
}

async function setStatus(item, status, collection) {
    const note = status !== 'pending' && collection === prev ? prompt('Nota de la revisión (opcional):', item.review_note || '') : undefined;
    const { data } = await axios.put(route('audits.commitments.update', item.id), { status, ...(note !== undefined && note !== null ? { review_note: note } : {}) });
    Object.assign(item, data);
}

async function removeCommitment(item) {
    if (!confirm('¿Quitar este compromiso?')) return;
    await axios.delete(route('audits.commitments.destroy', item.id));
    list.value = list.value.filter((c) => c.id !== item.id);
}

const statusIcon = { pending: Circle, done: CheckCircle2, dropped: XCircle };
const statusTone = { pending: 'text-fg-subtle', done: 'text-success', dropped: 'text-danger' };
const showTranscript = ref(false);
</script>

<template>
    <AuthenticatedLayout :title="audit.title">
        <PageHeader :title="audit.title" :description="`Periodo revisado: ${audit.period_from} al ${audit.period_to}. Creada por ${audit.creator || '—'}.`">
            <template v-if="open">
                <UiBadge v-if="recording" tone="danger" dot>Grabando {{ clock }}</UiBadge>
                <UiButton v-if="canRecord && !recording" :icon="CircleDot" @click="startRecording">Grabar reunión</UiButton>
                <UiButton v-if="recording" :icon="Square" @click="stopRecording">Detener</UiButton>
                <UiButton variant="primary" :loading="closing" @click="close">Cerrar y generar acta</UiButton>
            </template>
            <UiBadge v-else :tone="audit.status === 'closed' ? 'success' : 'warning'">{{ audit.status === 'closed' ? 'Cerrada' : 'Generando acta…' }}</UiBadge>
        </PageHeader>

        <UiAlert v-if="recording" tone="warning" class="mb-4">Esta reunión se está grabando. El audio se transcribe al cerrar y luego se borra.</UiAlert>

        <!-- Acta -->
        <template v-if="!open">
            <UiAlert v-if="audit.status === 'closing'" tone="info" class="mb-4">
                Generando el acta… <button type="button" class="ui-link" @click="router.reload()">Recargar</button>
            </UiAlert>
            <UiAlert v-else-if="audit.ai_status === 'error' || audit.ai_status === 'budget'" tone="danger" class="mb-4">
                {{ audit.ai_status === 'budget' ? 'La IA está pausada por el tope de gasto.' : 'La IA no pudo generar el acta.' }}
                <UiButton size="xs" :icon="RefreshCw" class="ml-2" @click="router.post(route('audits.minutes', audit.id))">Intentar de nuevo</UiButton>
            </UiAlert>
            <UiCard v-if="audit.summary" title="Acta" class="mb-4">
                <p class="whitespace-pre-line text-sm text-fg">{{ audit.summary }}</p>
                <div v-if="audit.operators_review.length" class="mt-4 grid gap-3 md:grid-cols-2">
                    <div v-for="r in audit.operators_review" :key="r.user_id" class="rounded-xl border border-line p-4">
                        <p class="mb-2 font-semibold text-fg">{{ r.name }}</p>
                        <p class="text-2xs font-semibold uppercase tracking-wide text-success">Fortalezas</p>
                        <ul class="mb-2 list-disc pl-5 text-sm text-fg"><li v-for="(x, i) in r.strengths" :key="i">{{ x }}</li></ul>
                        <p class="text-2xs font-semibold uppercase tracking-wide text-warning">Cuellos de botella</p>
                        <ul class="mb-2 list-disc pl-5 text-sm text-fg"><li v-for="(x, i) in r.bottlenecks" :key="i">{{ x }}</li></ul>
                        <p class="text-2xs font-semibold uppercase tracking-wide text-primary">Recomendaciones</p>
                        <ul class="list-disc pl-5 text-sm text-fg"><li v-for="(x, i) in r.recommendations" :key="i">{{ x }}</li></ul>
                    </div>
                </div>
                <div v-if="audit.has_transcript" class="mt-4">
                    <UiButton size="xs" variant="ghost" :icon="FileText" @click="showTranscript = !showTranscript">{{ showTranscript ? 'Ocultar' : 'Ver' }} transcripción</UiButton>
                    <p v-if="showTranscript" class="mt-2 max-h-80 overflow-y-auto whitespace-pre-line rounded-lg bg-subtle p-3 text-xs text-fg-muted">{{ audit.transcript }}</p>
                </div>
            </UiCard>
        </template>

        <div class="grid gap-4 xl:grid-cols-[22rem_1fr]">
            <!-- Operadores y compromisos anteriores -->
            <div class="space-y-4">
                <UiCard title="Operadores" :padded="false">
                    <ul class="divide-y divide-line">
                        <li v-for="p in participants" :key="p.id" class="px-5 py-3">
                            <p class="font-medium text-fg">{{ p.name }}</p>
                            <p v-if="!p.metrics" class="text-xs text-fg-subtle">Sin métricas en el periodo.</p>
                            <dl v-else class="mt-1 grid grid-cols-3 gap-2 text-xs">
                                <div><dt class="text-fg-subtle">Chats</dt><dd class="font-semibold tabular-nums text-fg">{{ p.metrics.chats_attended }}</dd></div>
                                <div><dt class="text-fg-subtle">1.ª resp.</dt><dd class="font-semibold tabular-nums text-fg">{{ mins(p.metrics.first_response_avg) }}</dd></div>
                                <div><dt class="text-fg-subtle">Sin resp.</dt><dd class="font-semibold tabular-nums" :class="p.metrics.unanswered_chats ? 'text-danger' : 'text-fg'">{{ p.metrics.unanswered_chats }}</dd></div>
                                <div><dt class="text-fg-subtle">Pedidos</dt><dd class="font-semibold tabular-nums text-fg">{{ p.metrics.orders_closed }}</dd></div>
                                <div><dt class="text-fg-subtle">Ventas</dt><dd class="font-semibold tabular-nums text-fg">{{ money(p.metrics.sales_amount, 0) }}</dd></div>
                                <div><dt class="text-fg-subtle">Molestos</dt><dd class="font-semibold tabular-nums" :class="p.metrics.negative ? 'text-danger' : 'text-fg'">{{ p.metrics.negative }}</dd></div>
                            </dl>
                        </li>
                    </ul>
                </UiCard>

                <UiCard v-if="prev.length" title="Compromisos anteriores" description="Marca si se cumplieron." :padded="false">
                    <ul class="divide-y divide-line">
                        <li v-for="c in prev" :key="c.id" class="px-5 py-3 text-sm">
                            <p class="text-fg">{{ c.description }}</p>
                            <p class="text-xs text-fg-subtle">{{ c.user }} · {{ c.audit }}<span v-if="c.due_date" :class="c.overdue && 'text-danger'"> · vence {{ c.due_date }}</span></p>
                            <p v-if="c.review_note" class="text-xs italic text-fg-muted">{{ c.review_note }}</p>
                            <div class="mt-1.5 flex gap-1">
                                <UiButton size="xs" :variant="c.status === 'done' ? 'soft' : 'ghost'" :icon="CheckCircle2" @click="setStatus(c, 'done', prev)">Cumplido</UiButton>
                                <UiButton size="xs" :variant="c.status === 'pending' ? 'soft' : 'ghost'" :icon="Circle" @click="setStatus(c, 'pending', prev)">Pendiente</UiButton>
                                <UiButton size="xs" :variant="c.status === 'dropped' ? 'soft' : 'ghost'" :icon="XCircle" @click="setStatus(c, 'dropped', prev)">Descartar</UiButton>
                            </div>
                        </li>
                    </ul>
                </UiCard>
            </div>

            <div class="space-y-4">
                <!-- Sala de voz -->
                <template v-if="open">
                    <VoiceRoom ref="room" :audit-id="audit.id" :thread="audit.thread" :configured="voice.configured" can-ask :can-dictate="canRecord" :assistant-name="voice.assistant_name || 'Jesy'"
                        @answer="onRoomAnswer" @asking="onRoomAsking" />
                    <p v-if="voice.configured" class="-mt-2 text-2xs text-fg-subtle">
                        Los operadores invitados entran desde «Mis compromisos» o con <button type="button" class="ui-link" @click="copyRoomLink">este enlace</button>.
                    </p>
                </template>

                <!-- Asistente -->
                <UiCard title="Asistente" :padded="false">
                    <div ref="scroller" class="max-h-[45vh] min-h-[10rem] space-y-4 overflow-y-auto px-4 py-4">
                        <p v-if="!chat.length" class="text-sm text-fg-subtle">Pregunta lo que necesites revisar, por ejemplo «¿qué reclamos tuvo cada uno en este periodo?». Las respuestas entran al acta.</p>
                        <div v-for="m in chat" :key="m.id" class="space-y-1.5">
                            <p class="ml-auto w-fit max-w-[85%] whitespace-pre-line rounded-2xl rounded-br-md bg-primary px-3 py-2 text-sm text-primary-fg">{{ m.question }}</p>
                            <div class="w-fit max-w-[90%] rounded-2xl rounded-bl-md border border-line px-3 py-2 text-sm text-fg">
                                <p v-if="m.pending" class="flex items-center gap-2 text-fg-muted"><Loader2 class="h-4 w-4 animate-spin" /> Revisando…</p>
                                <p v-else class="whitespace-pre-line" :class="m.status !== 'ok' && 'text-danger'" v-html="format(m.answer)" />
                                <p v-if="m.tools?.length" class="mt-1 flex items-center gap-1 text-2xs text-fg-subtle"><Wrench class="h-3 w-3" /> {{ m.tools.join(', ') }}</p>
                            </div>
                        </div>
                    </div>
                    <form v-if="open" class="flex items-end gap-2 border-t border-line p-3" @submit.prevent="ask">
                        <UiTextarea v-model="question" rows="2" class="flex-1" :disabled="!ready" placeholder="Pregunta al asistente…" @keydown.enter.exact.prevent="ask" />
                        <UiButton type="submit" variant="primary" icon-only :icon="Send" :loading="asking" :disabled="!ready || !question.trim()" aria-label="Preguntar" />
                    </form>
                </UiCard>

                <!-- Apuntes -->
                <UiCard v-if="open" title="Apuntes de la reunión">
                    <template #actions><span class="text-2xs text-fg-subtle">{{ notesState }}</span></template>
                    <UiTextarea v-model="notes" rows="5" placeholder="Acuerdos, observaciones, lo que dijo cada uno… Se usan para el acta." />
                </UiCard>

                <!-- Compromisos de esta auditoría -->
                <UiCard title="Compromisos" :description="open ? 'Agrégalos ahora o deja que el acta los proponga al cerrar.' : 'Acordados en esta auditoría. Se revisan en la siguiente.'" :padded="false">
                    <ul v-if="list.length" class="divide-y divide-line">
                        <li v-for="c in list" :key="c.id" class="flex items-start gap-3 px-5 py-3 text-sm">
                            <component :is="statusIcon[c.status]" :class="['mt-0.5 h-4 w-4 shrink-0', statusTone[c.status]]" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-fg">{{ c.description }}</span>
                                <span class="text-xs text-fg-subtle">{{ c.user || 'Todo el equipo' }}<span v-if="c.due_date"> · vence {{ c.due_date }}</span><span v-if="c.source === 'ai'"> · propuesto en el acta</span></span>
                            </span>
                            <UiSelect :model-value="c.status" size="sm" :options="Object.entries(statuses).map(([value, label]) => ({ value, label }))" @update:model-value="(v) => setStatus(c, v, list)" />
                            <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Quitar" @click="removeCommitment(c)" />
                        </li>
                    </ul>
                    <form class="grid gap-2 border-t border-line p-3 sm:grid-cols-[1fr_10rem_9rem_auto]" @submit.prevent="addCommitment">
                        <UiInput v-model="draft.description" size="sm" placeholder="Nuevo compromiso…" />
                        <UiSelect v-model="draft.user_id" size="sm" :options="userOptions" />
                        <UiInput v-model="draft.due_date" type="date" size="sm" />
                        <UiButton type="submit" size="sm" :icon="Plus" :disabled="!draft.description.trim()">Agregar</UiButton>
                    </form>
                </UiCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
