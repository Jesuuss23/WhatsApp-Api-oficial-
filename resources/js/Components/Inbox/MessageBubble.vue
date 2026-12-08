<script setup>
import { computed, ref } from 'vue';
import { CornerUpLeft, Download, FileText, Forward, Loader2, MapPin, Mic, RotateCcw, Star } from 'lucide-vue-next';
import LinkPreview from '@/Components/LinkPreview.vue';
import MessageStatus from '@/Components/Chat/MessageStatus.vue';

/** Burbuja de un mensaje (texto, multimedia, ubicación, cita y estado). */
const props = defineProps({
    msg: { type: Object, required: true },
    favorited: { type: Boolean, default: false },
});
const emit = defineEmits(['reply', 'forward', 'retry', 'transcribe', 'favorite', 'jump']);

const mine = computed(() => props.msg.from === 'agent');
// Mensaje de un participante de un grupo (en vivo llega con sender_name / sender_wa_id).
const author = computed(() => (mine.value ? null : props.msg.author ?? (props.msg.sender_name || (props.msg.sender_wa_id ? '+' + props.msg.sender_wa_id : null))));
const mapError = ref(false);

function parts(text) {
    if (!text) return [];
    const re = /https?:\/\/[^\s<>"']+/g;
    const out = [];
    let last = 0;
    let m;
    while ((m = re.exec(text)) !== null) {
        if (m.index > last) out.push({ text: text.slice(last, m.index) });
        out.push({ text: m[0], url: true });
        last = m.index + m[0].length;
    }
    if (last < text.length) out.push({ text: text.slice(last) });
    return out;
}

const mapsUrl = computed(() => {
    const l = props.msg.location;
    if (!l) return '#';
    return l.nombre_lugar
        ? `https://www.google.com/maps/search/${encodeURIComponent(l.nombre_lugar)}/@${l.latitud},${l.longitud},17z`
        : `https://www.google.com/maps/place/${l.latitud},${l.longitud}/@${l.latitud},${l.longitud},17z`;
});
const staticMap = computed(() => {
    const l = props.msg.location;
    return l?.latitud ? `https://staticmap.openstreetmap.de/staticmap.php?center=${l.latitud},${l.longitud}&zoom=16&size=600x300&markers=${l.latitud},${l.longitud},red-pushpin` : '';
});
// Un archivo recién llegado se está descargando; si pasaron más de 10 minutos, ya no llegó.
const mediaPending = computed(() => !props.msg.date || Date.now() - new Date(`${props.msg.date}T${props.msg.time || '00:00'}`).getTime() < 10 * 60 * 1000);
const isSticker = computed(() => props.msg.tipo === 'sticker' && props.msg.attachment?.url);
</script>

<template>
    <div :class="['flex', mine ? 'justify-end' : 'justify-start']">
        <div
            :id="'msg-' + msg.id"
            :class="[
                'group relative max-w-[88%] text-sm sm:max-w-[72%]',
                isSticker ? '' : ['rounded-2xl px-3 py-2 shadow-sm', mine ? 'rounded-br-md bg-bubble-out' : 'rounded-bl-md bg-bubble-in'],
                msg.status === 'failed' && 'ring-1 ring-danger/40',
            ]"
        >
            <!-- Acciones -->
            <div
                :class="[
                    'absolute bottom-full z-10 mb-1 flex items-center gap-0.5 rounded-lg border border-line bg-surface p-0.5 opacity-0 shadow-sm transition-opacity group-hover:opacity-100 focus-within:opacity-100',
                    // En celular van encima de la burbuja; en pantallas anchas, al costado.
                    'sm:bottom-auto sm:top-1 sm:mb-0',
                    mine ? 'right-0 sm:right-full sm:mr-1' : 'left-0 sm:left-full sm:ml-1',
                ]"
            >
                <button v-if="!msg.eliminado" type="button" class="rounded p-1 text-fg-subtle hover:bg-subtle hover:text-fg" title="Responder" aria-label="Responder" @click="emit('reply', msg)">
                    <CornerUpLeft class="h-3.5 w-3.5" />
                </button>
                <button type="button" class="rounded p-1 text-fg-subtle hover:bg-subtle hover:text-fg" title="Reenviar" aria-label="Reenviar" @click="emit('forward', msg)">
                    <Forward class="h-3.5 w-3.5" />
                </button>
            </div>

            <p v-if="author" class="mb-0.5 truncate text-xs font-semibold text-primary">{{ author }}</p>

            <!-- Cita -->
            <button
                v-if="msg.reply_to"
                type="button"
                class="mb-1.5 block w-full rounded-lg border-l-4 border-primary bg-fg/5 px-2.5 py-1.5 text-left text-xs"
                @click="emit('jump', msg.reply_to.id)"
            >
                <span class="block font-semibold text-primary">{{ msg.reply_to.from === 'agent' ? 'Tú' : 'Cliente' }}</span>
                <span class="block truncate text-fg-muted">{{ msg.reply_to.body }}</span>
            </button>

            <!-- Imagen -->
            <a v-if="msg.tipo === 'image' && msg.attachment?.url" :href="msg.attachment.url" target="_blank" rel="noopener" class="-mx-1 -mt-0.5 mb-1 block overflow-hidden rounded-xl">
                <img :src="msg.attachment.url" alt="Imagen" class="max-h-80 w-full object-cover" loading="lazy" />
            </a>

            <!-- Video -->
            <video v-if="msg.tipo === 'video' && msg.attachment?.url" controls preload="metadata" class="-mx-1 mb-1 max-h-80 rounded-xl">
                <source :src="msg.attachment.url" :type="msg.attachment.mime_type" />
            </video>

            <!-- Audio -->
            <div v-if="msg.tipo === 'audio' && msg.attachment?.url" class="space-y-1">
                <audio controls preload="none" class="h-9 w-64 max-w-full"><source :src="msg.attachment.url" :type="msg.attachment.mime_type" /></audio>
                <button v-if="!msg.transcripcion" type="button" class="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline" @click="emit('transcribe', msg)">
                    <Mic class="h-3 w-3" /> Transcribir
                </button>
                <p v-if="msg.transcripcion" class="rounded-lg border-l-2 border-warning bg-fg/5 p-2 text-xs italic text-fg-muted">“{{ msg.transcripcion }}”</p>
            </div>

            <!-- Archivo que todavía se está descargando -->
            <p v-if="['image', 'audio', 'video', 'document', 'sticker'].includes(msg.tipo) && !msg.attachment?.url" class="inline-flex items-center gap-1.5 text-xs italic text-fg-subtle">
                <Loader2 v-if="mediaPending" class="h-3 w-3 animate-spin" aria-hidden="true" />
                {{ { image: 'Foto', audio: 'Nota de voz', video: 'Video', document: 'Documento', sticker: 'Sticker' }[msg.tipo] }} · {{ mediaPending ? 'descargando…' : 'archivo no disponible' }}
            </p>

            <!-- Documento -->
            <a
                v-if="msg.tipo === 'document' && msg.attachment?.url"
                :href="msg.attachment.url"
                target="_blank"
                rel="noopener"
                class="mb-1 flex w-64 max-w-full items-center gap-3 rounded-xl border border-line bg-surface/70 p-2.5 hover:bg-surface"
            >
                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-danger-soft text-danger"><FileText class="h-5 w-5" /></span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-xs font-medium text-fg">{{ msg.attachment.filename || 'Documento' }}</span>
                    <span class="block text-2xs uppercase text-fg-subtle">{{ (msg.attachment.mime_type || '').split('/').pop() || 'archivo' }}</span>
                </span>
                <Download class="h-4 w-4 text-fg-subtle" />
            </a>

            <!-- Sticker -->
            <div v-if="isSticker" class="relative inline-block">
                <img :src="msg.attachment.url" alt="Sticker" class="max-h-32 max-w-[8rem]" loading="lazy" />
                <button
                    type="button"
                    :class="['absolute right-0 top-0 rounded-full bg-surface p-1 shadow opacity-0 group-hover:opacity-100', favorited ? 'text-warning' : 'text-fg-subtle']"
                    :aria-label="favorited ? 'Quitar de favoritos' : 'Agregar a favoritos'"
                    @click="emit('favorite', msg.attachment.ruta)"
                >
                    <Star class="h-3.5 w-3.5" :fill="favorited ? 'currentColor' : 'none'" />
                </button>
            </div>

            <!-- Ubicación -->
            <div v-if="msg.tipo === 'location' && msg.location" class="mb-1 w-64 max-w-full">
                <a :href="mapsUrl" target="_blank" rel="noopener" class="block h-32 overflow-hidden rounded-xl bg-subtle">
                    <img v-if="!mapError && staticMap" :src="staticMap" alt="Mapa" class="h-full w-full object-cover" loading="lazy" @error="mapError = true" />
                    <span v-else class="flex h-full items-center justify-center text-fg-subtle"><MapPin class="h-6 w-6" /></span>
                </a>
                <p v-if="msg.location.nombre_lugar" class="mt-1.5 text-xs font-medium text-fg">{{ msg.location.nombre_lugar }}</p>
                <p v-if="msg.location.direccion_lugar" class="text-2xs text-fg-muted">{{ msg.location.direccion_lugar }}</p>
                <a :href="mapsUrl" target="_blank" rel="noopener" class="text-xs font-medium text-primary hover:underline">Abrir en Google Maps</a>
            </div>

            <!-- Texto -->
            <p v-if="msg.body && !(msg.tipo === 'audio' && msg.body === msg.transcripcion)" class="whitespace-pre-wrap break-words leading-relaxed text-fg">
                <template v-for="(p, i) in parts(msg.body)" :key="i">
                    <a v-if="p.url" :href="p.text" target="_blank" rel="noopener noreferrer" class="break-all text-info underline">{{ p.text }}</a>
                    <template v-else>{{ p.text }}</template>
                </template>
            </p>
            <LinkPreview v-for="(url, i) in (msg.urls || []).slice(0, 1)" :key="'u' + i" :url="url" :is-agent="mine" />

            <!-- Pie -->
            <span :class="['mt-0.5 flex items-center justify-end gap-1 text-2xs text-fg-subtle', isSticker && 'rounded bg-surface/80 px-1']">
                <span v-if="mine && msg.sender" class="mr-auto truncate pr-2">{{ msg.sender }}</span>
                {{ msg.time }}
                <MessageStatus v-if="mine" :status="msg.status" />
            </span>

            <div v-if="mine && msg.status === 'failed'" class="mt-1.5 rounded-lg bg-danger-soft px-2 py-1.5 text-xs text-danger">
                <p class="font-semibold">No se envió</p>
                <p v-if="msg.error" class="text-fg-muted">{{ msg.error }}</p>
                <button v-if="msg.can_retry" type="button" class="mt-1 inline-flex items-center gap-1 font-semibold underline" @click="emit('retry', msg)">
                    <RotateCcw class="h-3 w-3" /> Reintentar
                </button>
            </div>
        </div>
    </div>
</template>
