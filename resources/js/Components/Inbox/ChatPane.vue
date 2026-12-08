<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import axios from 'axios';
import { ArrowDown, ArrowLeftRight, ChevronLeft, FileText, Loader2, PanelRight, Phone, ShoppingBag } from 'lucide-vue-next';
import { usePage } from '@inertiajs/vue3';
import { dial, phone } from '@/lib/phone/store';
import echo from '@/echo';
import { useMessageSender } from '@/composables/useMessageSender';
import { dayLabel } from '@/lib/format';
import { contactHandle, useLines } from '@/lib/lines';
import AdReferralCard from '@/Components/AdReferralCard.vue';
import Composer from '@/Components/Inbox/Composer.vue';
import ForwardModal from '@/Components/Inbox/ForwardModal.vue';
import MessageBubble from '@/Components/Inbox/MessageBubble.vue';
import TemplateModal from '@/Components/TemplateModal.vue';
import UiAvatar from '@/Components/ui/UiAvatar.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiSwitch from '@/Components/ui/UiSwitch.vue';

/**
 * Columna central: encabezado, mensajes y caja de escritura de una conversación.
 * Carga los últimos mensajes y pide los anteriores al subir; las filas fuera de
 * pantalla no se pintan (content-visibility), así un chat con miles de mensajes fluye.
 */
const props = defineProps({
    active: { type: Object, required: true },
    messages: { type: Array, default: () => [] },
    hasMore: { type: Boolean, default: false },
    panelOpen: { type: Boolean, default: false },
    aiOn: { type: Boolean, default: false },
});
const emit = defineEmits(['back', 'open', 'toggle-panel', 'toggle-ai', 'new-order', 'updated']);

const list = ref([...props.messages]);
const more = ref(props.hasMore);
const loadingOlder = ref(false);
const scroller = ref(null);
const composer = ref(null);
const replyTo = ref(null);
const forwarding = ref(null);
const showTemplate = ref(false);
const unseen = ref(0);
const atBottom = ref(true);
const favorites = ref([]);
const floating = ref('');
let floatTimer = null;

const sender = useMessageSender(props.active.id, list);
const { multi: multiLine, lineName, personal: personalLines } = useLines();
// Grupos de WhatsApp también salen por la línea y aceptan plantillas.
// Llamar desde el chat: solo líneas oficiales y con el teléfono web activo.
const pageProps = usePage();
const canCall = computed(() => pageProps.props.telephony?.browser && !props.active.personal_line_id
    && (props.active.channel ?? 'whatsapp') === 'whatsapp' && /^\d{7,15}$/.test(props.active.whatsapp_id || ''));
function callContact() {
    dial('+' + props.active.whatsapp_id, { contactId: props.active.contact_id, name: props.active.contact_name });
}
const isWhatsApp = computed(() => ['whatsapp', 'group'].includes(props.active.channel ?? 'whatsapp'));
const windowOpen = computed(() => props.active.window_open ?? true);

const rows = computed(() =>
    list.value.map((msg, i) => ({ msg, showDate: i === 0 || msg.date !== list.value[i - 1].date })),
);

// El desplazamiento hecho por código no muestra la fecha flotante.
let programmatic = 0;
function scrollToBottom(smooth = false) {
    nextTick(() => {
        const el = scroller.value;
        if (!el) return;
        programmatic = Date.now();
        el.scrollTo({ top: el.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
        unseen.value = 0;
    });
}

// Si cambia el alto visible (teclado del celular, cuadro de texto que crece,
// filas que terminan de medirse) y estábamos abajo, seguimos abajo.
let resizer = null;

async function loadOlder() {
    if (!more.value || loadingOlder.value || !list.value.length) return;
    loadingOlder.value = true;
    const el = scroller.value;
    const before = el.scrollHeight;
    try {
        const firstId = list.value.find((m) => m.id)?.id;
        const { data } = await axios.get(route('chat.messages', props.active.id), { params: { before: firstId } });
        list.value = [...data.messages, ...list.value];
        more.value = data.has_more;
        await nextTick();
        el.scrollTop += el.scrollHeight - before; // conservar la posición al agregar arriba
    } finally {
        loadingOlder.value = false;
    }
}

function onScroll() {
    const el = scroller.value;
    if (!el) return;
    atBottom.value = el.scrollHeight - el.scrollTop - el.clientHeight < 80;
    if (atBottom.value) unseen.value = 0;
    if (el.scrollTop < 300) loadOlder();

    // Fecha flotante mientras se desplaza
    if (Date.now() - programmatic < 600) return;
    const top = el.getBoundingClientRect().top;
    let label = '';
    for (const s of el.querySelectorAll('[data-day]')) {
        if (s.getBoundingClientRect().top <= top + 48) label = s.dataset.day;
        else break;
    }
    floating.value = label;
    clearTimeout(floatTimer);
    floatTimer = setTimeout(() => (floating.value = ''), 1200);
}

let readRequestPending = false;
let readAgain = false;
let pendingReadWhenVisible = false;
let paneDisposed = false;

function markActiveConversationRead() {
    if (document.visibilityState !== 'visible') {
        pendingReadWhenVisible = true;
        return;
    }
    if (readRequestPending) {
        readAgain = true;
        return;
    }

    readRequestPending = true;
    pendingReadWhenVisible = false;
    axios.post(route('chat.read', props.active.id))
        .catch(() => {
            pendingReadWhenVisible = true;
        })
        .finally(() => {
            readRequestPending = false;
            if (!paneDisposed && readAgain && document.visibilityState === 'visible') {
                readAgain = false;
                markActiveConversationRead();
            }
        });
}

function onVisibilityChange() {
    if (document.visibilityState === 'visible' && pendingReadWhenVisible) {
        markActiveConversationRead();
    }
}

function incoming(data) {
    const known = list.value.some((m) => (data.id && m.id === data.id) || (data.client_id && m.client_id === data.client_id));
    sender.upsert(data);
    if (data.from === 'contact') markActiveConversationRead();
    if (atBottom.value || data.from === 'agent') scrollToBottom(true);
    else if (!known) unseen.value++;
}

function jump(id) {
    const el = document.getElementById('msg-' + id);
    if (!el) return;
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    el.classList.add('ring-2', 'ring-warning');
    setTimeout(() => el.classList.remove('ring-2', 'ring-warning'), 1400);
}

function sendText(text, quoted) {
    sender.sendText(text, quoted);
    scrollToBottom(true);
}
function sendFile(payload) {
    sender.sendFile(payload);
    scrollToBottom(true);
}
function reply(msg) {
    replyTo.value = msg;
    composer.value?.focus();
}

async function transcribe(msg) {
    try {
        const { data } = await axios.post(route('audio.transcribe', { message: msg.id }));
        msg.transcripcion = data.text;
    } catch (e) {
        alert(e.response?.data?.error || 'No se pudo transcribir el audio.');
    }
}
async function loadFavorites() {
    try {
        const { data } = await axios.get('/api/stickers/favorites');
        favorites.value = Array.isArray(data) ? data : [];
    } catch {
        favorites.value = [];
    }
}
async function toggleFavorite(ruta) {
    await axios.post('/api/stickers/toggle-favorite', { ruta_archivo: ruta, nombre: '' });
    loadFavorites();
}

const channel = `conversation.${props.active.id}`;
onMounted(() => {
    document.addEventListener('visibilitychange', onVisibilityChange);
    scrollToBottom();
    requestAnimationFrame(() => scrollToBottom());
    if (window.ResizeObserver && scroller.value) {
        resizer = new ResizeObserver(() => atBottom.value && scrollToBottom());
        resizer.observe(scroller.value);
        if (scroller.value.firstElementChild) resizer.observe(scroller.value.firstElementChild);
    }
    loadFavorites();
    try {
        echo.private(channel)
            .listen('.message.received', incoming)
            .listen('.message.sent', incoming)
            .listen('.message.status', (d) => sender.applyStatus(d))
            .listen('.conversation.updated', (d) => emit('updated', d.conversation ?? d));
    } catch {
        /* sin tiempo real */
    }
});
onBeforeUnmount(() => {
    paneDisposed = true;
    document.removeEventListener('visibilitychange', onVisibilityChange);
    resizer?.disconnect();
    try {
        echo.leave(channel);
    } catch {
        /* nada */
    }
});

// Imágenes que terminan de cargar no deben sacar al usuario del final.
watch(() => list.value.length, () => atBottom.value && scrollToBottom());

defineExpose({ focusComposer: () => composer.value?.focus() });
</script>

<template>
    <section class="relative flex h-full min-h-0 min-w-0 flex-col bg-bubble-chat">
        <!-- Encabezado -->
        <header class="flex h-14 shrink-0 items-center gap-2 border-b border-line bg-surface px-2 sm:px-3">
            <UiButton variant="ghost" icon-only :icon="ChevronLeft" class="md:hidden" aria-label="Volver a la lista" @click="emit('back')" />
            <button type="button" class="flex min-w-0 flex-1 items-center gap-2.5 rounded-lg p-1 text-left hover:bg-subtle" @click="emit('toggle-panel')">
                <UiAvatar :name="active.contact_name" size="sm" />
                <span class="min-w-0">
                    <span class="block truncate text-sm font-semibold text-fg">{{ active.contact_name }}</span>
                    <span class="block truncate text-2xs text-fg-subtle">
                        {{ contactHandle(active) }}
                        <template v-if="active.personal_line_id"> · por {{ active.personal_line || 'número personal' }} (personal)</template>
                        <template v-else-if="(multiLine || personalLines.length) && isWhatsApp"> · por {{ lineName(active.line_id) }}</template>
                        <template v-if="active.asignado_a"> · {{ active.asignado_a }}</template>
                        <template v-if="!windowOpen"> · ventana de 24 h cerrada</template>
                    </span>
                </span>
            </button>
            <div v-if="active.channel !== 'group' && !active.personal_line_id" class="hidden items-center gap-2 rounded-lg border border-line px-2 py-1 sm:flex">
                <UiSwitch :model-value="aiOn" size="sm" @update:model-value="emit('toggle-ai')" />
                <span class="text-xs font-medium text-fg-muted">IA</span>
            </div>
            <UiButton v-if="isWhatsApp && !active.personal_line_id" variant="ghost" size="sm" :icon="FileText" class="hidden lg:inline-flex" @click="showTemplate = true">Plantilla</UiButton>
            <UiButton v-if="!active.personal_line_id" variant="ghost" size="sm" icon-only :icon="FileText" class="lg:hidden" aria-label="Enviar plantilla" @click="showTemplate = true" />
            <UiButton v-if="canCall" variant="ghost" size="sm" icon-only :icon="Phone" :disabled="phone.status !== 'ready'"
                :title="phone.status === 'ready' ? 'Llamar al cliente' : 'El teléfono web se está conectando'" aria-label="Llamar al cliente" @click="callContact" />
            <UiButton variant="soft" size="sm" :icon="ShoppingBag" class="hidden sm:inline-flex" @click="emit('new-order')">Pedido</UiButton>
            <UiButton
                variant="ghost"
                size="sm"
                icon-only
                :icon="PanelRight"
                :class="panelOpen && 'bg-subtle text-fg'"
                :aria-label="panelOpen ? 'Ocultar ficha del cliente' : 'Ver ficha del cliente'"
                title="Ficha del cliente (Alt+I)"
                @click="emit('toggle-panel')"
            />
        </header>

        <!-- El mismo cliente habló por otros números: cada número es un chat aparte -->
        <div v-if="active.other_lines?.length" class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-line bg-warning-soft/40 px-3 py-1.5 text-xs text-fg-muted sm:px-4">
            <ArrowLeftRight class="h-3.5 w-3.5 shrink-0 text-warning" aria-hidden="true" />
            <span>Este cliente también tiene historial con:</span>
            <template v-for="o in active.other_lines" :key="o.conversation_id">
                <button v-if="o.visible" type="button" class="font-medium text-primary hover:underline" @click="emit('open', { id: o.conversation_id })">
                    {{ o.line }}<template v-if="o.estado === 'cerrada'"> (cerrado)</template>
                </button>
                <span v-else class="font-medium">{{ o.line }}</span>
            </template>
        </div>

        <!-- Mensajes -->
        <div ref="scroller" class="min-h-0 flex-1 overflow-y-auto px-3 py-4 sm:px-6" @scroll.passive="onScroll">
            <div class="mx-auto flex max-w-3xl flex-col gap-1.5">
                <div v-if="loadingOlder" class="flex justify-center py-2 text-fg-subtle"><Loader2 class="h-4 w-4 animate-spin" /></div>
                <p v-else-if="!more && list.length" class="py-2 text-center text-2xs text-fg-subtle">Inicio de la conversación</p>

                <div v-for="{ msg, showDate } in rows" :key="msg.client_id || msg.id" class="lazy-row">
                    <div v-if="showDate" class="my-3 flex justify-center" :data-day="dayLabel(msg.date)">
                        <span class="rounded-full bg-surface px-3 py-1 text-2xs font-medium text-fg-muted shadow-sm">{{ dayLabel(msg.date) }}</span>
                    </div>
                    <div v-if="msg.referral_data" class="mb-1.5 max-w-sm"><AdReferralCard :referral="msg.referral_data" /></div>
                    <MessageBubble
                        :msg="msg"
                        :favorited="favorites.some((s) => s.ruta === msg.attachment?.ruta)"
                        @reply="reply"
                        @forward="(m) => (forwarding = m)"
                        @retry="(m) => sender.retry(m)"
                        @transcribe="transcribe"
                        @favorite="toggleFavorite"
                        @jump="jump"
                    />
                </div>
                <p v-if="!list.length" class="py-16 text-center text-sm text-fg-subtle">Todavía no hay mensajes en esta conversación.</p>
            </div>
        </div>

        <Transition enter-from-class="opacity-0" leave-to-class="opacity-0" enter-active-class="transition" leave-active-class="transition">
            <span v-if="floating" class="pointer-events-none absolute left-1/2 top-16 z-10 -translate-x-1/2 rounded-full bg-surface/95 px-3 py-1 text-2xs font-medium text-fg-muted shadow">
                {{ floating }}
            </span>
        </Transition>

        <button
            v-if="!atBottom"
            type="button"
            class="absolute bottom-24 right-5 z-10 flex h-10 items-center gap-1.5 rounded-full border border-line bg-surface px-3 text-xs font-medium text-fg shadow-pop"
            aria-label="Ir al último mensaje"
            @click="scrollToBottom(true)"
        >
            <ArrowDown class="h-4 w-4" />
            <span v-if="unseen" class="rounded-full bg-primary px-1.5 text-2xs text-primary-fg">{{ unseen }}</span>
        </button>

        <Composer
            ref="composer"
            v-model:reply-to="replyTo"
            :conversation-id="active.id"
            :window-open="windowOpen"
            :channel="active.channel ?? 'whatsapp'"
            @send-text="sendText"
            @send-file="sendFile"
            @template="showTemplate = true"
        />

        <ForwardModal v-if="forwarding" :message="forwarding" :conversation-id="active.id" @close="forwarding = null" />
        <TemplateModal v-if="showTemplate" :conversation-id="active.id" @close="showTemplate = false" />
    </section>
</template>
