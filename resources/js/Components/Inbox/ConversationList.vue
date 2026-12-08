<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import axios from 'axios';
import { useVirtualizer } from '@tanstack/vue-virtual';
import { Filter, Loader2, Phone, Plus, Search, Smartphone, X } from 'lucide-vue-next';
import echo from '@/echo';
import ConversationItem from '@/Components/Inbox/ConversationItem.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiSelect from '@/Components/ui/UiSelect.vue';
import UiTabs from '@/Components/ui/UiTabs.vue';
import UiEmpty from '@/Components/ui/UiEmpty.vue';
import { CHANNELS, useLines } from '@/lib/lines';
import { usePage } from '@inertiajs/vue3';

/**
 * Columna izquierda de la bandeja: búsqueda, filtros y lista virtualizada
 * (solo se dibujan las filas visibles, aunque haya miles de conversaciones).
 */
const props = defineProps({
    initial: { type: Object, default: () => ({ items: [], next_page: null }) },
    filters: { type: Object, default: () => ({}) },
    allTags: { type: Array, default: () => [] },
    activeId: { type: Number, default: null },
});
const emit = defineEmits(['open', 'new']);
const { lines, multi: multiLine, personal, tabs: lineTabs } = useLines();
const page = usePage();
const channels = computed(() => page.props.inbox?.channels ?? ['whatsapp']);

const items = ref([...(props.initial.items ?? [])]);
const nextPage = ref(props.initial.next_page);
const loading = ref(false);
const showFilters = ref(!!(props.filters.tag_id || props.filters.asignado_a || props.filters.no_leidos || props.filters.canal));
const searchInput = ref(null);

const f = reactive({
    search: props.filters.search || '',
    estado: props.filters.estado || null,
    asignado_a: props.filters.asignado_a || null,
    tag_id: props.filters.tag_id || null,
    no_leidos: !!props.filters.no_leidos,
    linea: props.filters.linea || null,
    personal: props.filters.personal || null,
    canal: props.filters.canal || null,
});

/*
 * Pestañas por tipo de número: «API WhatsApp» (líneas oficiales de Meta) y
 * «Evolution» (números personales por QR). Si un tipo tiene varios números,
 * debajo aparece uno por número. Alt + 1…9 salta a un número, Alt + 0 a «Todas».
 */
const showLineTabs = computed(() => lineTabs.value.length > 1);
const counts = ref({ all: 0, official: {}, personal: {} });
const sum = (obj, list) => list.reduce((n, item) => n + Number(obj?.[item.id] || 0), 0);
const groupTab = computed({
    get: () => (f.personal ? 'evo' : f.linea ? 'api' : 'all'),
    set: (key) => {
        f.linea = key === 'api' ? 'api' : null;
        f.personal = key === 'evo' ? 'todos' : null;
    },
});
const groupOptions = computed(() => [
    { value: 'all', label: 'Todas', count: counts.value.all || null },
    ...(lines.value.length ? [{ value: 'api', label: 'API WhatsApp', icon: Phone, count: sum(counts.value.official, lines.value) || null }] : []),
    ...(personal.value.length ? [{ value: 'evo', label: 'Evolution', icon: Smartphone, count: sum(counts.value.personal, personal.value) || null }] : []),
]);
// Números del tipo elegido (solo si hay más de uno).
const numberOptions = computed(() => {
    if (groupTab.value === 'api' && lines.value.length > 1) {
        return [{ value: 'api', label: 'Todos' }, ...lines.value.map((l) => ({ value: l.id, label: l.name, count: counts.value.official?.[l.id] || null }))];
    }
    if (groupTab.value === 'evo' && personal.value.length > 1) {
        return [{ value: 'todos', label: 'Todos' }, ...personal.value.map((p) => ({ value: p.id, label: p.name, count: counts.value.personal?.[p.id] || null }))];
    }
    return [];
});
const numberTab = computed({
    get: () => (groupTab.value === 'evo' ? f.personal : f.linea),
    set: (value) => {
        if (groupTab.value === 'evo') f.personal = value;
        else f.linea = value;
    },
});
let countsTimer = null;
async function loadCounts() {
    if (!showLineTabs.value) return;
    try {
        const { data } = await axios.get(route('chat.line-counts'));
        counts.value = data;
    } catch {
        /* se reintenta con el próximo cambio */
    }
}
const refreshCounts = () => {
    clearTimeout(countsTimer);
    countsTimer = setTimeout(loadCounts, 800);
};
function selectLine(index) {
    if (index === 0) {
        groupTab.value = 'all';
        return;
    }
    const tab = lineTabs.value[index - 1];
    if (!tab) return;
    f.linea = tab.kind === 'official' ? tab.id : null;
    f.personal = tab.kind === 'personal' ? tab.id : null;
}

const estadoTabs = [
    { value: null, label: 'Todos' },
    { value: 'humano', label: 'Asesor' },
    { value: 'bot', label: 'IA' },
];
const activeFilterCount = computed(() => [f.asignado_a, f.tag_id, f.no_leidos, !showLineTabs.value && f.linea, f.canal].filter(Boolean).length);

const params = (page = 1) => ({
    page,
    search: f.search || undefined,
    estado: f.estado || undefined,
    asignado_a: f.asignado_a || undefined,
    tag_id: f.tag_id || undefined,
    no_leidos: f.no_leidos ? 1 : undefined,
    linea: f.linea || undefined,
    personal: f.personal || undefined,
    canal: f.canal || undefined,
});

let reqId = 0;
async function reload() {
    const id = ++reqId;
    loading.value = true;
    try {
        const { data } = await axios.get(route('chat.list'), { params: params(1) });
        if (id !== reqId) return;
        items.value = data.items;
        nextPage.value = data.next_page;
        scroller.value?.scrollTo({ top: 0 });
    } finally {
        if (id === reqId) loading.value = false;
    }
}

async function loadMore() {
    if (!nextPage.value || loading.value) return;
    loading.value = true;
    try {
        const { data } = await axios.get(route('chat.list'), { params: params(nextPage.value) });
        const known = new Set(items.value.map((c) => c.id));
        items.value.push(...data.items.filter((c) => !known.has(c.id)));
        nextPage.value = data.next_page;
    } finally {
        loading.value = false;
    }
}

let searchTimer = null;
watch(() => f.search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(reload, 300);
});
watch(() => [f.estado, f.asignado_a, f.tag_id, f.no_leidos, f.linea, f.personal, f.canal], reload);

function clearFilters() {
    Object.assign(f, { asignado_a: null, tag_id: null, no_leidos: false, canal: null });
    if (!showLineTabs.value) f.linea = null;
}

// Lista virtual
const scroller = ref(null);
const virtualizer = useVirtualizer(
    computed(() => ({
        count: items.value.length,
        getScrollElement: () => scroller.value,
        estimateSize: () => 84,
        overscan: 8,
        getItemKey: (i) => items.value[i]?.id ?? i,
    })),
);
const rows = computed(() => virtualizer.value.getVirtualItems());
const totalSize = computed(() => virtualizer.value.getTotalSize());
const measure = (el) => el && virtualizer.value.measureElement(el);

watch(rows, (r) => {
    const last = r[r.length - 1];
    if (last && last.index >= items.value.length - 10) loadMore();
});

// Tiempo real: la conversación que cambia sube al primer lugar.
function lineMatches(conv) {
    if (f.linea === 'api' && conv.personal_line_id) return false;
    if (f.linea && f.linea !== 'api') {
        if (conv.personal_line_id) return false;
        const line = conv.line_id ?? lines.value.find((l) => l.is_default)?.id;
        if (line !== f.linea) return false;
    }
    if (f.personal === 'todos' && !conv.personal_line_id) return false;
    if (f.personal && f.personal !== 'todos' && conv.personal_line_id !== f.personal) return false;
    return true;
}
function matches(conv) {
    if (f.estado === 'bot' && conv.estado !== 'bot') return false;
    if (f.estado === 'humano' && conv.estado === 'bot') return false;
    if (f.asignado_a === 'sin_asignar' && conv.asignado_id) return false;
    if (f.no_leidos && !conv.unread_count) return false;
    if (f.canal && (conv.channel ?? 'whatsapp') !== f.canal) return false;
    if (!lineMatches(conv)) return false;
    if (f.tag_id && !conv.tags?.some((t) => t.id === f.tag_id)) return false;
    if (f.search) {
        const q = f.search.toLowerCase();
        if (!(conv.contact_name || '').toLowerCase().includes(q) && !(conv.whatsapp_id || '').includes(q)) return false;
    }
    return true;
}
function onUpdated(data) {
    const conv = data.conversation ?? data;
    if (!conv?.id || conv.contact_name === undefined) return;
    const index = items.value.findIndex((c) => c.id === conv.id);
    if (index !== -1) items.value.splice(index, 1);
    const before = index !== -1 ? items.value[index] : null;
    // Si el chat cambió de línea y ya no corresponde a la pestaña, sale de la lista.
    const merged = { ...(before ?? {}), ...conv };
    if (conv.estado !== 'cerrada' && (before ? lineMatches(merged) : matches(merged))) items.value.unshift(merged);
    refreshCounts();
}
// Cada número personal tiene su propio canal: solo lo escuchan quienes lo atienden.
const personalChannels = computed(() => personal.value.map((p) => `conversations.personal.${p.id}`));
onMounted(() => {
    try {
        echo.private('conversations').listen('.conversation.updated', onUpdated);
        personalChannels.value.forEach((name) => echo.private(name).listen('.conversation.updated', onUpdated));
    } catch {
        /* sin tiempo real */
    }
    loadCounts();
});
onBeforeUnmount(() => {
    try {
        echo.private('conversations').stopListening('.conversation.updated', onUpdated);
        personalChannels.value.forEach((name) => echo.leave(name));
    } catch {
        /* nada */
    }
});

function move(delta) {
    if (!items.value.length) return;
    const index = items.value.findIndex((c) => c.id === props.activeId);
    const next = items.value[Math.min(Math.max(index + delta, 0), items.value.length - 1)];
    if (next && next.id !== props.activeId) {
        emit('open', next);
        virtualizer.value.scrollToIndex(items.value.indexOf(next), { align: 'auto' });
    }
}

/** El chat abierto se marca como leído en la lista. */
function markRead(id) {
    const conv = items.value.find((c) => c.id === id);
    if (conv?.unread_count) {
        conv.unread_count = 0;
        refreshCounts();
    }
}
watch(() => props.activeId, (id) => id && markRead(id), { immediate: true });

defineExpose({ move, selectLine, focusSearch: () => searchInput.value?.focus(), reload });
</script>

<template>
    <div class="flex h-full min-h-0 flex-col bg-surface">
        <div class="space-y-3 border-b border-line p-3">
            <div class="flex items-center gap-2">
                <h2 class="flex-1 text-base font-semibold text-fg">Chats</h2>
                <UiButton size="sm" variant="ghost" icon-only :icon="Filter" :aria-label="showFilters ? 'Ocultar filtros' : 'Mostrar filtros'" :class="(showFilters || activeFilterCount) && 'text-primary'" @click="showFilters = !showFilters" />
                <UiButton size="sm" variant="primary" :icon="Plus" @click="emit('new')">Nuevo</UiButton>
            </div>
            <UiInput ref="searchInput" v-model="f.search" :icon="Search" type="search" placeholder="Buscar nombre, número o mensaje" aria-label="Buscar conversaciones">
                <template v-if="f.search" #trailing>
                    <button type="button" class="rounded p-1 text-fg-subtle hover:text-fg" aria-label="Limpiar búsqueda" @click="f.search = ''"><X class="h-3.5 w-3.5" /></button>
                </template>
            </UiInput>
            <UiTabs v-if="showLineTabs" v-model="groupTab" :options="groupOptions" variant="underline" size="sm" aria-label="Tipo de número" />
            <UiTabs v-if="showLineTabs && numberOptions.length" v-model="numberTab" :options="numberOptions" size="sm" aria-label="Número" />
            <UiTabs v-model="f.estado" :options="estadoTabs" size="sm" class="w-full [&>button]:flex-1 [&>button]:justify-center" />
            <div v-if="showFilters" class="grid grid-cols-2 gap-2">
                <UiSelect v-model="f.asignado_a" size="sm" aria-label="Asignación">
                    <option :value="null">Todos los asesores</option>
                    <option value="mi">Mis chats</option>
                    <option value="sin_asignar">Sin asignar</option>
                </UiSelect>
                <UiSelect v-model="f.tag_id" size="sm" aria-label="Etiqueta">
                    <option :value="null">Todas las etiquetas</option>
                    <option v-for="t in allTags" :key="t.id" :value="t.id">{{ t.nombre }}</option>
                </UiSelect>
                <UiSelect v-if="channels.length > 1" v-model="f.canal" size="sm" aria-label="Canal" class="col-span-2">
                    <option :value="null">Todos los canales</option>
                    <option v-for="c in channels" :key="c" :value="c">{{ CHANNELS[c] }}</option>
                </UiSelect>
                <UiSelect v-if="multiLine && !showLineTabs" v-model="f.linea" size="sm" aria-label="Número de WhatsApp" class="col-span-2">
                    <option :value="null">Todos los números</option>
                    <option v-for="l in lines" :key="l.id" :value="l.id">{{ l.label }}</option>
                </UiSelect>
                <label class="col-span-2 flex items-center justify-between gap-2 text-xs text-fg-muted">
                    <span class="flex items-center gap-2"><input v-model="f.no_leidos" type="checkbox" class="ui-checkbox" /> Solo no leídos</span>
                    <button v-if="activeFilterCount" type="button" class="font-medium text-primary hover:underline" @click="clearFilters">Quitar filtros</button>
                </label>
            </div>
        </div>

        <div ref="scroller" class="relative min-h-0 flex-1 overflow-y-auto" role="list" aria-label="Conversaciones">
            <div v-if="loading && !items.length" class="flex justify-center py-10 text-fg-subtle"><Loader2 class="h-5 w-5 animate-spin" /></div>
            <UiEmpty v-else-if="!items.length" compact :icon="Search" title="Sin conversaciones" description="Prueba con otra búsqueda o quita los filtros." />
            <div v-else class="relative w-full" :style="{ height: totalSize + 'px' }">
                <div
                    v-for="row in rows"
                    :key="row.key"
                    :ref="measure"
                    :data-index="row.index"
                    class="absolute left-0 top-0 w-full border-b border-line/70"
                    :style="{ transform: `translateY(${row.start}px)` }"
                    role="listitem"
                >
                    <ConversationItem :conv="items[row.index]" :active="items[row.index].id === activeId" @click="emit('open', items[row.index])" />
                </div>
            </div>
            <div v-if="loading && items.length" class="flex justify-center py-3 text-fg-subtle"><Loader2 class="h-4 w-4 animate-spin" /></div>
        </div>
    </div>
</template>
