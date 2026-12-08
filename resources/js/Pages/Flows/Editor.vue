<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FlowNode from '@/Components/Flows/FlowNode.vue';
import NodeConfig from '@/Components/Flows/NodeConfig.vue';
import RunDetail from '@/Components/Flows/RunDetail.vue';
import { META, defaults, outputs, uid } from '@/Components/Flows/nodeMeta';
import { Head, Link, router } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, ChevronLeft, History, Pause, Play, Redo2, Settings2, Undo2, X, GitCommitVertical, FlaskConical, Search } from 'lucide-vue-next';
import { UiBadge, UiButton, UiCheckbox, UiField, UiInput, UiModal, UiSelect, UiTextarea } from '@/Components/ui';
import { Background } from '@vue-flow/background';
import { Controls } from '@vue-flow/controls';
import { VueFlow, MarkerType, useVueFlow } from '@vue-flow/core';
import { MiniMap } from '@vue-flow/minimap';
import axios from 'axios';
import { computed, markRaw, onBeforeUnmount, onMounted, provide, reactive, ref, watch } from 'vue';
import '@vue-flow/core/dist/style.css';
import '@vue-flow/core/dist/theme-default.css';
import '@vue-flow/controls/dist/style.css';
import '@vue-flow/minimap/dist/style.css';

const props = defineProps({
    flow: Object,
    graph: Object,
    readonly: Boolean,
    highlight: Object,
    versions: Array,
    catalog: Object,
    tags: Array,
    users: Array,
    roles: Array,
});

const { project, fitView, addSelectedNodes, removeSelectedNodes, getSelectedNodes } = useVueFlow();

// ------------------------------------------------------------------
// Estado del lienzo
// ------------------------------------------------------------------
const edgeStyle = { type: 'smoothstep', markerEnd: MarkerType.ArrowClosed, style: { strokeWidth: 2 } };
const toNode = (n) => ({ id: n.id, type: n.type, position: n.position || { x: 0, y: 0 }, data: { ...(n.data || {}) }, deletable: n.type !== 'trigger' });
const toEdge = (e) => ({ ...edgeStyle, id: e.id || uid('e'), source: e.source, target: e.target, sourceHandle: e.sourceHandle || 'next' });

const nodes = ref((props.graph?.nodes || []).map(toNode));
const edges = ref((props.graph?.edges || []).map(toEdge));
const nodeTypes = Object.fromEntries(Object.keys(props.catalog.types).map((t) => [t, markRaw(FlowNode)]));

const settings = reactive({
    name: props.flow.name,
    description: props.flow.description || '',
    reentry: props.flow.reentry,
    cooldown_minutes: props.flow.cooldown_minutes,
    pause_ai: props.flow.pause_ai,
});

const selectedId = ref(null);
const selected = computed(() => nodes.value.find((n) => n.id === selectedId.value) || null);

const errors = ref([]);
const warnings = ref([]);
const errorNodes = computed(() => new Set(errors.value.map((e) => e.node).filter(Boolean)));
const highlightSet = computed(() => new Set(props.highlight?.nodes || []));

provide('flowEditor', {
    catalog: props.catalog,
    tags: props.tags,
    users: props.users,
    roles: props.roles,
    errorNodes,
    highlight: highlightSet,
});

const serialize = () => ({
    nodes: nodes.value.map((n) => ({ id: n.id, type: n.type, position: { x: Math.round(n.position.x), y: Math.round(n.position.y) }, data: n.data })),
    edges: edges.value.map((e) => ({ id: e.id, source: e.source, target: e.target, sourceHandle: e.sourceHandle || 'next' })),
});

// ------------------------------------------------------------------
// Conexiones
// ------------------------------------------------------------------
// Si se arrastra al revés (desde la entrada de un paso hasta la salida de otro,
// o hasta el disparador), la conexión se da vuelta: siempre va de salida a entrada.
function normalize(c) {
    const node = (id) => nodes.value.find((n) => n.id === id);
    const backwards = node(c.target)?.type === 'trigger'
        || (c.sourceHandle == null && c.targetHandle != null && node(c.source)?.type !== 'trigger');
    return backwards
        ? { source: c.target, target: c.source, sourceHandle: c.targetHandle || 'next', targetHandle: null }
        : { source: c.source, target: c.target, sourceHandle: c.sourceHandle || 'next', targetHandle: null };
}

// Vue Flow también pasa por aquí cada conexión que ya está en el lienzo (al
// agregarla y al cargar el flujo): esa no cuenta como «salida ya usada», si no
// se borraba apenas se creaba.
function isValidConnection(raw) {
    const c = normalize(raw);
    if (props.readonly || c.source === c.target) return false;
    const target = nodes.value.find((n) => n.id === c.target);
    if (!target || target.type === 'trigger') return false;
    return !edges.value.some((e) => e.source === c.source && (e.sourceHandle || 'next') === c.sourceHandle
        && (raw.id ? e.id !== raw.id : true));
}

function onConnect(raw) {
    if (!isValidConnection(raw)) return;
    edges.value = [...edges.value, toEdge({ ...normalize(raw), id: uid('e') })];
}

// Si cambian los botones u opciones de un nodo, se quitan las conexiones de salidas que ya no existen.
watch(() => nodes.value.map((n) => [n.id, outputs(n).join('|')].join(':')).join(','), () => {
    const valid = new Set(nodes.value.flatMap((n) => outputs(n).map((o) => `${n.id}:${o}`)));
    const ids = new Set(nodes.value.map((n) => n.id));
    const kept = edges.value.filter((e) => ids.has(e.target) && valid.has(`${e.source}:${e.sourceHandle || 'next'}`));
    if (kept.length !== edges.value.length) edges.value = kept;
});

// ------------------------------------------------------------------
// Agregar nodos (arrastrar o clic)
// ------------------------------------------------------------------
const canvas = ref(null);
const palette = computed(() => {
    const groups = { action: [], logic: [] };
    Object.entries(props.catalog.types).forEach(([type, def]) => { if (groups[def.group]) groups[def.group].push({ type, ...def }); });
    return groups;
});

function addNode(type, position) {
    const node = toNode({ id: uid('n'), type, position, data: defaults(type) });
    nodes.value = [...nodes.value, node];
    selectedId.value = node.id;
    return node;
}

function onDragStart(e, type) {
    e.dataTransfer.setData('application/flow-node', type);
    e.dataTransfer.effectAllowed = 'move';
}

function onDrop(e) {
    const type = e.dataTransfer?.getData('application/flow-node');
    if (!type || props.readonly) return;
    const bounds = canvas.value.getBoundingClientRect();
    addNode(type, project({ x: e.clientX - bounds.left - 120, y: e.clientY - bounds.top - 30 }));
}

// Clic en la paleta: si hay un paso elegido, el nuevo va a su derecha y se conecta a su primera salida libre.
function addAtCenter(type) {
    const from = selected.value;
    if (from) {
        const free = outputs(from).find((o) => !edges.value.some((e) => e.source === from.id && (e.sourceHandle || 'next') === o));
        const node = addNode(type, { x: from.position.x + 320, y: from.position.y + (free ? 0 : 160) });
        if (free) edges.value = [...edges.value, toEdge({ id: uid('e'), source: from.id, target: node.id, sourceHandle: free })];
        return;
    }
    const maxY = Math.max(...nodes.value.map((n) => n.position.y), 0);
    const minX = Math.min(...nodes.value.map((n) => n.position.x), 0);
    addNode(type, { x: minX, y: maxY + 200 });
}

function removeNode(id) {
    nodes.value = nodes.value.filter((n) => n.id !== id || n.type === 'trigger');
    edges.value = edges.value.filter((e) => e.source !== id && e.target !== id);
    if (selectedId.value === id) selectedId.value = null;
}

function duplicateNode(node) {
    const copy = toNode({ ...node, id: uid('n'), position: { x: node.position.x + 40, y: node.position.y + 60 }, data: JSON.parse(JSON.stringify(node.data)) });
    nodes.value = [...nodes.value, copy];
    selectedId.value = copy.id;
}

// ------------------------------------------------------------------
// Deshacer / rehacer y copiar / pegar
// ------------------------------------------------------------------
const history = [];
const future = [];
let applying = false;
let historyTimer = null;
let lastSnapshot = JSON.stringify(serialize());

watch([nodes, edges], () => {
    if (applying) return;
    clearTimeout(historyTimer);
    historyTimer = setTimeout(() => {
        const snap = JSON.stringify(serialize());
        if (snap === lastSnapshot) return;
        history.push(lastSnapshot);
        if (history.length > 80) history.shift();
        future.length = 0;
        lastSnapshot = snap;
        scheduleSave();
    }, 300);
}, { deep: true });

function restore(snap) {
    applying = true;
    const g = JSON.parse(snap);
    nodes.value = g.nodes.map(toNode);
    edges.value = g.edges.map(toEdge);
    lastSnapshot = snap;
    if (selectedId.value && !nodes.value.some((n) => n.id === selectedId.value)) selectedId.value = null;
    setTimeout(() => { applying = false; scheduleSave(); }, 0);
}

function undo() {
    if (!history.length) return;
    future.push(lastSnapshot);
    restore(history.pop());
}

function redo() {
    if (!future.length) return;
    history.push(lastSnapshot);
    restore(future.pop());
}

let clipboard = null;
function copySelection() {
    const picked = getSelectedNodes.value.filter((n) => n.type !== 'trigger');
    if (!picked.length) return;
    const ids = new Set(picked.map((n) => n.id));
    clipboard = {
        nodes: picked.map((n) => ({ id: n.id, type: n.type, position: { ...n.position }, data: JSON.parse(JSON.stringify(n.data)) })),
        edges: edges.value.filter((e) => ids.has(e.source) && ids.has(e.target)).map((e) => ({ ...e })),
    };
}

function paste() {
    if (!clipboard || props.readonly) return;
    const map = {};
    const newNodes = clipboard.nodes.map((n) => {
        map[n.id] = uid('n');
        return toNode({ ...n, id: map[n.id], position: { x: n.position.x + 60, y: n.position.y + 60 }, data: JSON.parse(JSON.stringify(n.data)) });
    });
    const newEdges = clipboard.edges.map((e) => toEdge({ ...e, id: uid('e'), source: map[e.source], target: map[e.target] }));
    nodes.value = [...nodes.value, ...newNodes];
    edges.value = [...edges.value, ...newEdges];
    removeSelectedNodes(getSelectedNodes.value);
    addSelectedNodes(newNodes.map((n) => nodes.value.find((x) => x.id === n.id)).filter(Boolean));
    // El siguiente pegado se desplaza un poco más.
    clipboard.nodes = clipboard.nodes.map((n) => ({ ...n, position: { x: n.position.x + 60, y: n.position.y + 60 } }));
}

function onKey(e) {
    const tag = (e.target?.tagName || '').toLowerCase();
    if (['input', 'textarea', 'select'].includes(tag) || e.target?.isContentEditable) return;
    const mod = e.ctrlKey || e.metaKey;
    if (!mod) return;
    const key = e.key.toLowerCase();
    if (key === 'z' && !e.shiftKey) { e.preventDefault(); undo(); }
    else if ((key === 'z' && e.shiftKey) || key === 'y') { e.preventDefault(); redo(); }
    else if (key === 'c') copySelection();
    else if (key === 'v') { e.preventDefault(); paste(); }
    else if (key === 's') { e.preventDefault(); save(); }
}

const templates = ref([]);
onMounted(() => {
    window.addEventListener('keydown', onKey);
    axios.get('/api/templates').then(({ data }) => { templates.value = Array.isArray(data) ? data : []; }).catch(() => {});
    window.addEventListener('beforeunload', warnUnsaved);
    if (props.readonly) return;
    validateNow();
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    window.removeEventListener('beforeunload', warnUnsaved);
    clearTimeout(saveTimer);
});

// ------------------------------------------------------------------
// Guardado, publicación, prueba
// ------------------------------------------------------------------
const saveState = ref('saved'); // saved | pending | saving | error
const unpublished = ref(props.flow.unpublished);
let saveTimer = null;

function warnUnsaved(e) {
    if (saveState.value === 'pending' || saveState.value === 'saving') { e.preventDefault(); e.returnValue = ''; }
}

function scheduleSave() {
    if (props.readonly) return;
    saveState.value = 'pending';
    clearTimeout(saveTimer);
    saveTimer = setTimeout(save, 1200);
}
watch(settings, scheduleSave, { deep: true });

async function save() {
    if (props.readonly) return;
    clearTimeout(saveTimer);
    saveState.value = 'saving';
    try {
        const { data } = await axios.put(route('flows.update', props.flow.id), { ...settings, graph: serialize() });
        errors.value = data.errors;
        warnings.value = data.warnings;
        unpublished.value = data.unpublished;
        saveState.value = 'saved';
        return true;
    } catch (e) {
        saveState.value = 'error';
        return false;
    }
}

async function validateNow() {
    await save();
}

const publishing = ref(false);
const publishNote = ref('');
async function publish() {
    if (!(await save())) return;
    if (errors.value.length) { showProblems.value = true; return; }
    publishing.value = true;
    router.post(route('flows.publish', props.flow.id), { note: publishNote.value }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => { unpublished.value = false; publishNote.value = ''; },
        onError: (errs) => { errors.value = Object.values(errs).flat().map((message) => ({ node: null, message })); showProblems.value = true; },
        onFinish: () => (publishing.value = false),
    });
}

const showProblems = ref(false);
const showVersions = ref(false);
const showSettings = ref(false);

function restoreVersion(v) {
    if (confirm(`¿Restaurar la versión ${v.version}? Reemplaza el borrador actual y se publica como versión nueva.`)) {
        router.post(route('flows.restore', [props.flow.id, v.id]), {}, { onSuccess: () => router.reload() });
    }
}

// Probar con un contacto
const testOpen = ref(false);
const testQuery = ref('');
const testResults = ref([]);
const testError = ref(null);
const runId = ref(null);
let searchTimer = null;

watch(testQuery, (q) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(async () => {
        const { data } = await axios.get(route('flows.conversations'), { params: { q } });
        testResults.value = data;
    }, 250);
});

function openTest() {
    testOpen.value = true;
    testError.value = null;
    testQuery.value = testQuery.value || ' ';
}

async function runTest(c) {
    testError.value = null;
    if (!(await save())) return;
    if (!confirm(`Se enviarán mensajes reales a ${c.name} (${c.phone}) con el borrador actual. ¿Continuar?`)) return;
    try {
        const { data } = await axios.post(route('flows.test', props.flow.id), { conversation_id: c.conversation_id });
        testOpen.value = false;
        runId.value = data.run_id;
    } catch (e) {
        testError.value = e.response?.data?.message || 'No se pudo iniciar la prueba.';
    }
}

function toggleActive() {
    router.post(route('flows.toggle', props.flow.id), {}, { preserveScroll: true });
}

function centerNode(id) {
    selectedId.value = id;
    fitView({ nodes: [id], padding: 2, duration: 300 });
}

const saveLabel = computed(() => ({ saved: 'Guardado', pending: 'Cambios sin guardar', saving: 'Guardando…', error: 'No se pudo guardar' }[saveState.value]));
const reentryLabels = { always: 'Cada vez que se cumpla el disparador', once: 'Solo una vez por conversación', cooldown: 'Con un tiempo mínimo entre entradas' };
const input = 'ui-input py-1.5 text-xs';
</script>

<template>
    <Head :title="`Flujo · ${settings.name}`" />
    <AuthenticatedLayout full-bleed hide-mobile-tabs>
        <template #topbar>
            <div class="flex min-w-0 items-center gap-2">
                <Link :href="route('flows.index')" class="inline-flex items-center gap-1 text-xs font-medium text-fg-subtle hover:text-fg"><ChevronLeft class="h-4 w-4" />Flujos</Link>
                <span class="text-fg-subtle">/</span>
                <input v-model="settings.name" :disabled="readonly" aria-label="Nombre del flujo" class="w-56 min-w-0 rounded-md border-0 bg-transparent px-1 py-0.5 text-sm font-semibold text-fg hover:bg-subtle focus:bg-subtle focus:ring-0" />
                <UiBadge :tone="flow.status === 'active' ? 'success' : flow.status === 'paused' ? 'neutral' : 'warning'" dot>
                    {{ flow.status === 'active' ? 'Activo' : flow.status === 'paused' ? 'Pausado' : 'Borrador' }}<span v-if="flow.version"> · v{{ flow.version }}</span>
                </UiBadge>
                <span v-if="!readonly" :class="['hidden text-xs sm:inline', saveState === 'error' ? 'text-danger' : 'text-fg-subtle']">{{ saveLabel }}</span>
                <span v-if="!readonly && unpublished && flow.version" class="hidden text-xs text-warning md:inline">· cambios sin publicar</span>
            </div>
        </template>

        <div class="flex min-h-0 flex-1 flex-col text-xs">
            <!-- Barra de herramientas -->
            <div class="flex flex-wrap items-center gap-1.5 border-b border-line bg-surface px-3 py-2">
                <template v-if="!readonly">
                    <UiButton size="sm" variant="ghost" icon-only :icon="Undo2" aria-label="Deshacer" title="Deshacer (Ctrl+Z)" @click="undo" />
                    <UiButton size="sm" variant="ghost" icon-only :icon="Redo2" aria-label="Rehacer" title="Rehacer (Ctrl+Y)" @click="redo" />
                    <span class="mx-1 h-5 w-px bg-line" />
                    <UiButton size="sm" :variant="errors.length ? 'danger-soft' : 'ghost'" :icon="errors.length ? AlertTriangle : CheckCircle2" @click="showProblems = !showProblems">
                        {{ errors.length ? `${errors.length} por corregir` : 'Sin errores' }}<span v-if="warnings.length" class="text-warning"> · {{ warnings.length }} aviso(s)</span>
                    </UiButton>
                    <div class="ml-auto flex flex-wrap items-center gap-1.5">
                        <UiButton size="sm" variant="ghost" :icon="Settings2" :class="showSettings && 'bg-subtle'" @click="showSettings = !showSettings">Ajustes</UiButton>
                        <UiButton size="sm" variant="ghost" :icon="GitCommitVertical" :class="showVersions && 'bg-subtle'" @click="showVersions = !showVersions">Versiones</UiButton>
                        <UiButton size="sm" variant="ghost" :icon="History" :href="route('flows.runs.index', { flow: flow.id })">Historial</UiButton>
                        <UiButton size="sm" :icon="FlaskConical" @click="openTest">Probar</UiButton>
                        <UiButton v-if="flow.version" size="sm" :icon="flow.status === 'active' ? Pause : Play" @click="toggleActive">{{ flow.status === 'active' ? 'Pausar' : 'Activar' }}</UiButton>
                        <UiButton size="sm" variant="primary" :loading="publishing" @click="publish">Publicar</UiButton>
                    </div>
                </template>
                <template v-else>
                    <span class="font-medium text-success">Viendo la ruta de la ejecución #{{ highlight.run }}<span v-if="highlight.version"> (versión {{ highlight.version }})</span></span>
                    <div class="ml-auto flex gap-1.5">
                        <UiButton size="sm" @click="runId = highlight.run">Detalle</UiButton>
                        <UiButton size="sm" variant="primary" :href="route('flows.edit', flow.id)">Volver al editor</UiButton>
                    </div>
                </template>
            </div>

            <div class="flex min-h-0 flex-1">
                <!-- Paleta -->
                <aside v-if="!readonly" class="hidden w-56 shrink-0 space-y-4 overflow-y-auto border-r border-line bg-surface p-3 md:block">
                    <div v-for="(items, group) in palette" :key="group">
                        <p class="mb-1.5 text-2xs font-semibold uppercase tracking-wider text-fg-subtle">{{ group === 'action' ? 'Acciones' : 'Lógica' }}</p>
                        <div class="space-y-1">
                            <div
                                v-for="item in items"
                                :key="item.type"
                                draggable="true"
                                class="flex cursor-grab select-none items-center gap-2 rounded-lg border border-line px-2 py-1.5 hover:border-primary/50 hover:bg-primary-soft/40"
                                @dragstart="onDragStart($event, item.type)"
                                @click="addAtCenter(item.type)"
                            >
                                <span :class="['flex h-6 w-6 items-center justify-center rounded-md', META[item.type]?.color]"><component :is="META[item.type]?.icon" class="h-3.5 w-3.5" /></span>
                                <span class="font-medium text-fg">{{ item.label }}</span>
                            </div>
                        </div>
                    </div>
                    <p class="text-2xs leading-snug text-fg-subtle">Arrastra o haz clic para agregar. Conecta los puntos con el siguiente paso. Ctrl+C / Ctrl+V copia, Supr elimina.</p>
                </aside>

                <!-- Lienzo -->
                <div ref="canvas" class="relative flex-1 bg-canvas" @drop.prevent="onDrop" @dragover.prevent>
                    <VueFlow
                        v-model:nodes="nodes"
                        v-model:edges="edges"
                        :node-types="nodeTypes"
                        :default-edge-options="edgeStyle"
                        :is-valid-connection="isValidConnection"
                        connection-mode="strict"
                        :connection-radius="40"
                        :nodes-draggable="!readonly"
                        :nodes-connectable="!readonly"
                        :edges-updatable="false"
                        :delete-key-code="readonly ? null : ['Delete', 'Backspace']"
                        :min-zoom="0.2"
                        :max-zoom="1.6"
                        fit-view-on-init
                        @connect="onConnect"
                        @node-click="({ node }) => (selectedId = node.id)"
                        @pane-click="selectedId = null"
                    >
                        <Background pattern-color="rgb(var(--c-line-strong))" :gap="20" />
                        <Controls position="bottom-left" />
                        <MiniMap pannable zoomable position="bottom-right" />
                    </VueFlow>

                    <!-- Problemas -->
                    <div v-if="showProblems && (errors.length || warnings.length)" class="absolute left-3 top-3 z-10 max-h-[60%] w-80 space-y-1.5 overflow-y-auto rounded-xl border border-line bg-surface p-3 shadow-pop">
                        <div class="mb-1 flex items-center justify-between">
                            <p class="font-semibold text-fg">Revisión del flujo</p>
                            <UiButton size="xs" variant="ghost" icon-only :icon="X" aria-label="Cerrar" @click="showProblems = false" />
                        </div>
                        <button v-for="(e, i) in errors" :key="'e' + i" type="button" class="block w-full rounded-lg bg-danger-soft p-2 text-left text-danger" @click="e.node && centerNode(e.node)">{{ e.message }}</button>
                        <button v-for="(w, i) in warnings" :key="'w' + i" type="button" class="block w-full rounded-lg bg-warning-soft p-2 text-left text-fg-muted" @click="w.node && centerNode(w.node)">{{ w.message }}</button>
                    </div>
                </div>

                <!-- Panel derecho -->
                <aside v-if="selected || showSettings || showVersions" class="absolute inset-y-0 right-0 z-20 w-80 shrink-0 overflow-y-auto border-l border-line bg-surface p-4 shadow-pop lg:static lg:shadow-none">
                    <template v-if="showVersions">
                        <div class="mb-3 flex items-center justify-between">
                            <p class="text-sm font-semibold text-fg">Versiones publicadas</p>
                            <UiButton size="xs" variant="ghost" icon-only :icon="X" aria-label="Cerrar" @click="showVersions = false" />
                        </div>
                        <UiField label="Nota para la próxima publicación" class="mb-3">
                            <input v-model="publishNote" :class="input" placeholder="Qué cambió" />
                        </UiField>
                        <p v-if="!versions.length" class="text-fg-subtle">Aún no se publica ninguna versión.</p>
                        <div v-for="v in versions" :key="v.id" class="flex justify-between gap-2 border-t border-line py-2">
                            <div>
                                <p class="font-medium text-fg">v{{ v.version }} <span v-if="v.current" class="text-success">· en uso</span></p>
                                <p class="text-fg-subtle">{{ v.at }}<span v-if="v.by"> · {{ v.by }}</span></p>
                                <p v-if="v.note" class="text-fg-muted">{{ v.note }}</p>
                            </div>
                            <UiButton v-if="!v.current" size="xs" variant="ghost" @click="restoreVersion(v)">Restaurar</UiButton>
                        </div>
                    </template>

                    <template v-else-if="showSettings && !selected">
                        <div class="mb-3 flex items-center justify-between">
                            <p class="text-sm font-semibold text-fg">Ajustes del flujo</p>
                            <UiButton size="xs" variant="ghost" icon-only :icon="X" aria-label="Cerrar" @click="showSettings = false" />
                        </div>
                        <fieldset :disabled="readonly" class="space-y-3">
                            <UiField label="Descripción"><textarea v-model="settings.description" rows="2" :class="input"></textarea></UiField>
                            <UiField label="Una conversación puede entrar">
                                <select v-model="settings.reentry" :class="input">
                                    <option v-for="(l, k) in reentryLabels" :key="k" :value="k">{{ l }}</option>
                                </select>
                            </UiField>
                            <UiField v-if="settings.reentry === 'cooldown'" label="Minutos mínimos entre entradas">
                                <input v-model.number="settings.cooldown_minutes" type="number" min="1" :class="input" />
                            </UiField>
                            <UiCheckbox v-model="settings.pause_ai" label="Si el flujo responde un mensaje del cliente, la IA no responde ese mensaje" />
                            <div class="space-y-1 rounded-lg bg-subtle p-3 text-fg-muted">
                                <p class="font-medium text-fg">Límites de seguridad</p>
                                <p>Máximo {{ catalog.limits.max_messages_per_run }} mensajes por ejecución y {{ catalog.limits.max_messages_per_conversation_hour }} por conversación en una hora.</p>
                                <p>Un paso se puede repetir {{ catalog.limits.max_node_visits }} veces seguidas sin una espera.</p>
                            </div>
                        </fieldset>
                    </template>

                    <template v-else-if="selected">
                        <div class="mb-3 flex items-center justify-between">
                            <p class="flex items-center gap-2 text-sm font-semibold text-fg">
                                <span :class="['flex h-6 w-6 items-center justify-center rounded-md', META[selected.type]?.color]"><component :is="META[selected.type]?.icon" class="h-3.5 w-3.5" /></span>
                                {{ catalog.types[selected.type]?.label }}
                            </p>
                            <UiButton size="xs" variant="ghost" icon-only :icon="X" aria-label="Cerrar" @click="selectedId = null" />
                        </div>
                        <NodeConfig :key="selected.id" :node="selected" :readonly="readonly" @remove="removeNode(selected.id)" @duplicate="duplicateNode(selected)" />
                    </template>
                </aside>
            </div>
        </div>

        <!-- Probar con un contacto -->
        <UiModal :show="testOpen" title="Probar con un contacto" description="Corre el borrador ahora con la conversación elegida. Los mensajes se envían de verdad: usa tu propio número." size="sm" @close="testOpen = false">
            <UiInput v-model="testQuery" :icon="Search" placeholder="Buscar por nombre o número" autofocus />
            <p v-if="testError" class="mt-2 text-xs text-danger">{{ testError }}</p>
            <div class="mt-3 max-h-64 divide-y divide-line overflow-y-auto">
                <button v-for="c in testResults" :key="c.conversation_id" type="button" class="flex w-full justify-between px-1 py-2 text-left text-sm hover:bg-subtle" @click="runTest(c)">
                    <span><span class="font-medium text-fg">{{ c.name }}</span> <span class="text-fg-subtle">{{ c.phone }}</span></span>
                    <span class="text-xs text-fg-subtle">{{ c.estado }}</span>
                </button>
                <p v-if="!testResults.length" class="py-3 text-sm text-fg-subtle">Sin resultados.</p>
            </div>
        </UiModal>

        <datalist id="flow-templates"><option v-for="tpl in templates" :key="tpl.id" :value="tpl.name">{{ tpl.language }}</option></datalist>
        <RunDetail v-if="runId" :run-id="runId" :show-flow-link="!readonly" @close="runId = null" />
    </AuthenticatedLayout>
</template>
