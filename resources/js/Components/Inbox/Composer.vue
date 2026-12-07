<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { clearDraft, readDraft, saveDraft } from '@/lib/drafts';
import { FileText, Mic, Pause, Paperclip, Play, SendHorizontal, X, Zap } from 'lucide-vue-next';
import CommandPopup from '@/Components/CommandPopup.vue';
import MediaPicker from '@/Components/Inbox/MediaPicker.vue';
import UiButton from '@/Components/ui/UiButton.vue';

/**
 * Caja de escritura: texto (Enter envía, Shift+Enter salta línea), "/" para
 * respuestas rápidas, adjuntos, nota de voz y aviso de la ventana de 24 h.
 */
const props = defineProps({
    conversationId: { type: Number, required: true },
    windowOpen: { type: Boolean, default: true },
    channel: { type: String, default: 'whatsapp' },
});
const emit = defineEmits(['send-text', 'send-file', 'template']);
const replyTo = defineModel('replyTo', { default: null });

const text = ref('');
const textarea = ref(null);
const commands = ref(null);
const showMedia = ref(false);
const sendingCommand = ref(false);
const isTouch = typeof window !== 'undefined' && ('ontouchstart' in window || navigator.maxTouchPoints > 0);
const commandMode = computed(() => text.value.startsWith('/'));

// Borrador por chat: al cambiar de conversación y volver, lo escrito sigue ahí.
onMounted(() => {
    const draft = readDraft(props.conversationId);
    if (draft) {
        text.value = draft;
        nextTick(resize);
    }
});
let draftTimer = null;
watch(text, (value) => {
    clearTimeout(draftTimer);
    draftTimer = setTimeout(() => saveDraft(props.conversationId, value), 300);
});
onBeforeUnmount(() => {
    clearTimeout(draftTimer);
    saveDraft(props.conversationId, text.value);
});

function resize() {
    const el = textarea.value;
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 160) + 'px';
}

function send() {
    const value = text.value;
    if (!value.trim()) return;
    text.value = '';
    clearDraft(props.conversationId);
    emit('send-text', value, replyTo.value);
    replyTo.value = null;
    nextTick(resize);
}

function onKeydown(e) {
    if (commandMode.value && commands.value?.hasResults() && ['ArrowUp', 'ArrowDown', 'Enter'].includes(e.key)) {
        commands.value.onKeyDown(e);
        return;
    }
    if (e.key === 'Escape' && replyTo.value) {
        replyTo.value = null;
        return;
    }
    if (e.key === 'Enter' && !e.shiftKey && !isTouch) {
        e.preventDefault();
        send();
    }
}

function onFile(payload) {
    emit('send-file', { ...payload, replyTo: replyTo.value });
    replyTo.value = null;
}

// Nota de voz
const recording = ref(false);
const paused = ref(false);
const seconds = ref(0);
let recorder = null;
let chunks = [];
let timer = null;
let micStream = null;

async function startRecording() {
    try {
        micStream = await navigator.mediaDevices.getUserMedia({ audio: true });
        const mimeType = MediaRecorder.isTypeSupported('audio/webm;codecs=opus') ? 'audio/webm;codecs=opus' : 'audio/ogg;codecs=opus';
        recorder = new MediaRecorder(micStream, { mimeType });
        chunks = [];
        recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data);
        recorder.onstop = () => {
            clearInterval(timer);
            micStream?.getTracks().forEach((t) => t.stop());
            if (recorder._cancelled) return;
            const type = recorder.mimeType || 'audio/webm';
            const file = new File([new Blob(chunks, { type })], `audio.${type.includes('ogg') ? 'ogg' : 'webm'}`, { type });
            emit('send-file', { file, tipo: 'audio', replyTo: replyTo.value });
            replyTo.value = null;
        };
        recorder.start(1000);
        recording.value = true;
        paused.value = false;
        seconds.value = 0;
        timer = setInterval(() => !paused.value && seconds.value++, 1000);
    } catch (e) {
        alert('No se pudo acceder al micrófono: ' + e.message);
    }
}
function togglePause() {
    if (recorder?.state === 'recording') {
        recorder.pause();
        paused.value = true;
    } else if (recorder?.state === 'paused') {
        recorder.resume();
        paused.value = false;
    }
}
function stopRecording(cancel = false) {
    if (!recorder) return;
    recorder._cancelled = cancel;
    if (recorder.state === 'paused') recorder.resume();
    recorder.stop();
    recording.value = false;
    paused.value = false;
}
const clock = (s) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
onBeforeUnmount(() => recording.value && stopRecording(true));

defineExpose({
    focus: () => textarea.value?.focus(),
    insert(value) {
        text.value = value;
        nextTick(() => {
            resize();
            textarea.value?.focus();
        });
    },
});
</script>

<template>
    <div class="safe-bottom shrink-0 border-t border-line bg-surface px-3 py-2.5">
        <div v-if="!windowOpen" class="mb-2 flex items-center gap-3 rounded-lg bg-warning-soft px-3 py-2 text-xs text-fg-muted">
            <template v-if="channel === 'whatsapp' || channel === 'group'">
                <span class="flex-1">{{ channel === 'group' ? 'Nadie del grupo escribió en las últimas 24 h.' : 'Pasaron más de 24 h desde el último mensaje del cliente.' }} WhatsApp solo permite enviar una plantilla.</span>
                <UiButton size="xs" variant="secondary" :icon="FileText" @click="emit('template')">Plantilla</UiButton>
            </template>
            <span v-else class="flex-1">Pasaron más de 24 h desde el último mensaje del cliente. {{ channel === 'instagram' ? 'Instagram' : 'Messenger' }} no permite escribirle hasta que vuelva a escribir.</span>
        </div>

        <div v-if="replyTo" class="mb-2 flex items-center gap-2 rounded-lg border-l-4 border-primary bg-subtle px-3 py-1.5 text-xs">
            <div class="min-w-0 flex-1">
                <p class="font-semibold text-primary">Respondiendo a {{ replyTo.from === 'contact' ? 'cliente' : 'tu mensaje' }}</p>
                <p class="truncate text-fg-muted">{{ replyTo.body || 'Archivo' }}</p>
            </div>
            <button type="button" class="rounded p-1 text-fg-subtle hover:text-fg" aria-label="Cancelar respuesta" @click="replyTo = null"><X class="h-4 w-4" /></button>
        </div>

        <div class="relative flex items-end gap-1.5">
            <CommandPopup
                v-if="commandMode"
                ref="commands"
                :search-text="text"
                :conversation-id="conversationId"
                @close="text = ''"
                @sending="(v) => (sendingCommand = v)"
            />

            <UiButton variant="ghost" icon-only :icon="Paperclip" aria-label="Adjuntar archivo" title="Adjuntar" @click="showMedia = true" />
            <UiButton variant="ghost" icon-only :icon="Zap" class="hidden sm:inline-flex" aria-label="Respuestas rápidas" title="Respuestas rápidas (/)" @click="text = '/'; textarea?.focus()" />

            <template v-if="!recording">
                <textarea
                    ref="textarea"
                    v-model="text"
                    rows="1"
                    class="ui-input max-h-40 min-h-[2.25rem] flex-1 resize-none py-2 leading-5"
                    :placeholder="windowOpen ? 'Escribe un mensaje…' : channel === 'whatsapp' || channel === 'group' ? 'Ventana cerrada: usa una plantilla' : 'Ventana cerrada: espera a que el cliente escriba'"
                    aria-label="Mensaje"
                    @input="resize"
                    @keydown="onKeydown"
                />
                <UiButton v-if="!text.trim()" variant="ghost" icon-only :icon="Mic" aria-label="Grabar nota de voz" title="Nota de voz" @click="startRecording" />
                <UiButton v-else variant="primary" icon-only :icon="SendHorizontal" :loading="sendingCommand" aria-label="Enviar" title="Enviar (Enter)" @click="send" />
            </template>

            <div v-else class="flex h-9 flex-1 items-center gap-2 rounded-lg bg-danger-soft px-3">
                <span :class="['h-2 w-2 rounded-full bg-danger', !paused && 'animate-pulse']" />
                <span class="font-mono text-sm font-medium text-danger tabular-nums">{{ clock(seconds) }}</span>
                <span class="flex-1 text-xs text-fg-muted">{{ paused ? 'En pausa' : 'Grabando…' }}</span>
                <UiButton size="sm" variant="ghost" icon-only :icon="X" aria-label="Descartar" @click="stopRecording(true)" />
                <UiButton size="sm" variant="ghost" icon-only :icon="paused ? Play : Pause" :aria-label="paused ? 'Continuar' : 'Pausar'" @click="togglePause" />
                <UiButton size="sm" variant="primary" icon-only :icon="SendHorizontal" aria-label="Enviar nota de voz" @click="stopRecording()" />
            </div>
        </div>

        <MediaPicker v-if="showMedia" @close="showMedia = false" @send="onFile" />
    </div>
</template>
