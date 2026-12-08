<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { Keyboard, MessageCircle } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ChatPane from '@/Components/Inbox/ChatPane.vue';
import ContactPanel from '@/Components/Inbox/ContactPanel.vue';
import ConversationList from '@/Components/Inbox/ConversationList.vue';
import AvailabilityToggle from '@/Components/Inbox/AvailabilityToggle.vue';
import NewChatModal from '@/Components/NewChatModal.vue';
import OrderCardModal from '@/Components/OrderCardModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiEmpty from '@/Components/ui/UiEmpty.vue';
import UiModal from '@/Components/ui/UiModal.vue';
import { cachePage } from '@/lib/offlinePages';

/**
 * Bandeja de tres paneles: lista de conversaciones, chat y ficha del cliente.
 * En el celular se ve un panel a la vez (lista → chat → ficha).
 */
const props = defineProps({
    conversations: { type: Object, default: () => ({ items: [], next_page: null }) },
    allTags: { type: Array, default: () => [] },
    agents: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    active: { type: Object, default: null },
    messages: { type: Array, default: () => [] },
    hasMoreMessages: { type: Boolean, default: false },
    panel: { type: Object, default: null },
    paymentMethods: { type: Array, default: () => [] },
    deliveryZones: { type: Array, default: () => [] },
    routing: { type: Object, default: null },
});

const listRef = ref(null);
const paneRef = ref(null);
const current = ref(props.active ? { ...props.active } : null);
watch(() => props.active, (v) => (current.value = v ? { ...v } : null));

const panelOpen = ref(readPanel());
const showNewChat = ref(false);
const showOrder = ref(false);
const showHelp = ref(false);
const aiOn = computed(() => current.value?.estado === 'bot');

function readPanel() {
    try {
        return localStorage.getItem('inbox:panel') !== '0';
    } catch {
        return true;
    }
}
watch(panelOpen, (v) => {
    try {
        localStorage.setItem('inbox:panel', v ? '1' : '0');
    } catch {
        /* nada */
    }
});
const inertiaPage = usePage();
// En pantallas medianas la ficha se abre encima del chat: empieza cerrada.
onMounted(() => {
    if (window.innerWidth < 1280) panelOpen.value = false;
    // Copia de la bandeja para abrir la app sin señal.
    cachePage('/chat', inertiaPage.version);
});

function open(conv) {
    if (conv.id === current.value?.id) return;
    router.visit(route('chat.show', conv.id), {
        only: ['active', 'messages', 'hasMoreMessages', 'panel', 'paymentMethods', 'deliveryZones'],
        preserveState: true,
        preserveScroll: true,
    });
}

function back() {
    router.visit(route('chat.index'), { only: ['active', 'messages', 'hasMoreMessages', 'panel'], preserveState: true });
}

async function toggleAi() {
    const before = current.value.estado;
    current.value.estado = before === 'bot' ? 'pendiente' : 'bot';
    try {
        const { data } = await axios.post(route('chat.toggle-ai', current.value.id));
        current.value.estado = data.estado;
    } catch (e) {
        current.value.estado = before;
        alert(e.response?.data?.error || 'No se pudo cambiar quién atiende.');
    }
}

function onUpdated(conv) {
    if (!current.value || conv.id !== current.value.id) return;
    Object.assign(current.value, {
        estado: conv.estado ?? current.value.estado,
        asignado_id: conv.asignado_id ?? current.value.asignado_id,
        asignado_a: conv.asignado_a ?? current.value.asignado_a,
        // El chat puede pasar de un número personal a la línea oficial (o al revés).
        personal_line_id: conv.personal_line_id !== undefined ? conv.personal_line_id : current.value.personal_line_id,
        personal_line: conv.personal_line !== undefined ? conv.personal_line : current.value.personal_line,
        line_id: conv.line_id !== undefined ? conv.line_id : current.value.line_id,
        tags: conv.tags ?? current.value.tags,
    });
}

// Atajos de teclado
const typing = (e) => ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName) || e.target.isContentEditable;
function onKey(e) {
    if (document.querySelector('[role="dialog"]')) return;
    if (e.altKey && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
        e.preventDefault();
        listRef.value?.move(e.key === 'ArrowDown' ? 1 : -1);
    } else if (e.altKey && /^Digit[0-9]$/.test(e.code)) {
        // Alt + 1…9: línea de la pestaña; Alt + 0: todas.
        e.preventDefault();
        listRef.value?.selectLine(Number(e.code.slice(5)));
    } else if (e.altKey && e.key.toLowerCase() === 'i' && current.value) {
        e.preventDefault();
        panelOpen.value = !panelOpen.value;
    } else if (e.altKey && e.key.toLowerCase() === 'n') {
        e.preventDefault();
        showNewChat.value = true;
    } else if (typing(e)) {
        return;
    } else if (e.key === '/') {
        e.preventDefault();
        listRef.value?.focusSearch();
    } else if (e.key === '?') {
        showHelp.value = true;
    } else if (e.key === 'r' && current.value) {
        e.preventDefault();
        paneRef.value?.focusComposer();
    } else if (e.key === 'Escape' && current.value) {
        panelOpen.value && window.innerWidth < 1280 ? (panelOpen.value = false) : null;
    }
}
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));

const shortcuts = [
    ['Ctrl', 'K', 'Buscar cliente o pantalla'],
    ['/', null, 'Buscar en la lista de chats'],
    ['Alt', '↓ / ↑', 'Chat siguiente / anterior'],
    ['Alt', '1…9 / 0', 'Cambiar de línea (0: todas)'],
    ['R', null, 'Escribir en el chat abierto'],
    ['Enter', null, 'Enviar (Shift + Enter: nueva línea)'],
    ['/', null, 'Dentro del mensaje: respuestas rápidas'],
    ['Alt', 'I', 'Mostrar u ocultar la ficha del cliente'],
    ['Alt', 'N', 'Nuevo chat con plantilla'],
    ['?', null, 'Ver estos atajos'],
];
</script>

<template>
    <Head :title="current ? current.contact_name : 'Chats'" />
    <AuthenticatedLayout full-bleed :hide-mobile-tabs="!!current">
        <template #topbar>
            <div class="flex items-center gap-2">
                <h1 class="text-sm font-semibold text-fg">Bandeja de chats</h1>
                <button type="button" class="hidden items-center gap-1 rounded-md px-1.5 py-0.5 text-2xs text-fg-subtle hover:bg-subtle hover:text-fg sm:inline-flex" @click="showHelp = true">
                    <Keyboard class="h-3.5 w-3.5" /> Atajos <kbd class="ui-kbd">?</kbd>
                </button>
                <AvailabilityToggle v-if="routing" :status="routing" class="ml-1" />
            </div>
        </template>

        <div class="flex min-h-0 flex-1">
            <!-- Lista -->
            <div :class="['min-h-0 w-full shrink-0 border-r border-line md:w-80 xl:w-[22rem]', current ? 'hidden md:block' : 'block']">
                <ConversationList
                    ref="listRef"
                    :initial="conversations"
                    :filters="filters"
                    :all-tags="allTags"
                    :active-id="current?.id ?? null"
                    @open="open"
                    @new="showNewChat = true"
                />
            </div>

            <!-- Chat -->
            <div :class="['min-h-0 min-w-0 flex-1', current ? 'flex' : 'hidden md:flex']">
                <ChatPane
                    v-if="current"
                    :key="current.id"
                    ref="paneRef"
                    class="flex-1"
                    :active="current"
                    :messages="messages"
                    :has-more="hasMoreMessages"
                    :panel-open="panelOpen"
                    :ai-on="aiOn"
                    @back="back"
                    @open="open"
                    @toggle-panel="panelOpen = !panelOpen"
                    @toggle-ai="toggleAi"
                    @new-order="showOrder = true"
                    @updated="onUpdated"
                />
                <div v-else class="flex flex-1 items-center justify-center bg-bubble-chat">
                    <UiEmpty :icon="MessageCircle" title="Elige una conversación" description="Selecciona un chat de la lista para responder. Usa Alt + ↓ para ir al siguiente.">
                        <UiButton variant="primary" @click="showNewChat = true">Nuevo chat</UiButton>
                    </UiEmpty>
                </div>
            </div>

            <!-- Ficha del cliente -->
            <template v-if="current && panelOpen">
                <div class="fixed inset-0 z-40 bg-overlay/40 xl:hidden" @click="panelOpen = false" />
                <div class="fixed inset-y-0 right-0 z-50 w-[22rem] max-w-full border-l border-line shadow-pop xl:static xl:z-auto xl:shadow-none">
                    <ContactPanel
                        :key="current.id"
                        :active="current"
                        :panel="panel"
                        :agents="agents"
                        :ai-on="aiOn"
                        @close="panelOpen = false"
                        @toggle-ai="toggleAi"
                        @assigned="(d) => Object.assign(current, d)"
                        @tags="(t) => (current.tags = t)"
                        @renamed="(d) => (current.contact_name = d.contact_name)"
                        @new-order="showOrder = true"
                    />
                </div>
            </template>
        </div>

        <NewChatModal v-if="showNewChat" @close="showNewChat = false" />
        <OrderCardModal
            v-if="current && showOrder"
            :is-open="showOrder"
            :conversation="current"
            :contact="panel?.contact ?? { id: current.contact_id, whatsapp_id: current.whatsapp_id, nombre_whatsapp: current.contact_name }"
            :payment-methods="paymentMethods"
            :delivery-zones="deliveryZones"
            @close="showOrder = false"
        />

        <UiModal :show="showHelp" title="Atajos de teclado" size="sm" @close="showHelp = false">
            <ul class="divide-y divide-line">
                <li v-for="(s, i) in shortcuts" :key="i" class="flex items-center justify-between gap-4 py-2 text-sm">
                    <span class="text-fg-muted">{{ s[2] }}</span>
                    <span class="flex shrink-0 items-center gap-1"><kbd class="ui-kbd">{{ s[0] }}</kbd><kbd v-if="s[1]" class="ui-kbd">{{ s[1] }}</kbd></span>
                </li>
            </ul>
        </UiModal>
    </AuthenticatedLayout>
</template>
