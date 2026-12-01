<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FlowNode from '@/Components/Flows/FlowNode.vue';
import NodeConfig from '@/Components/Flows/NodeConfig.vue';
import RunDetail from '@/Components/Flows/RunDetail.vue';
import { META, defaults, outputs, uid } from '@/Components/Flows/nodeMeta';
import { Head, Link, router } from '@inertiajs/vue3';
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
function isValidConnection(c) {
    if (props.readonly || c.source === c.target) return false;
    const target = nodes.value.find((n) => n.id === c.target);
    if (!target || target.type === 'trigger') return false;
    return !edges.value.some((e) => e.source === c.source && (e.sourceHandle || 'next') === (c.sourceHandle || 'next'));
}

function onConnect(c) {
    if (!isValidConnection(c)) return;
    edges.value = [...edges.value, toEdge({ ...c, id: uid('e') })];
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
const input = 'w-full border border-gray-200 rounded-xl px-2.5 py-2 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500';
</script>

<template>
    <Head :title="`Flujo · ${settings.name}`" />
    <AuthenticatedLayout>
        <div class="flex flex-col h-[calc(100vh-4rem)] text-xs">
            <!-- Barra superior -->
            <div class="bg-white border-b border-gray-200 px-4 py-2.5 flex flex-wrap items-center gap-2">
                <Link :href="route('flows.index')" class="text-gray-500 hover:text-gray-800 font-bold">← Flujos</Link>
                <input v-model="settings.name" :disabled="readonly" class="font-bold text-sm text-gray-900 border-0 border-b border-transparent hover:border-gray-200 focus:border-blue-500 focus:ring-0 px-1 py-0.5 min-w-0 w-56" />
                <span :class="['px-2 py-0.5 rounded-md font-bold', flow.status === 'active' ? 'bg-emerald-100 text-emerald-800' : flow.status === 'paused' ? 'bg-slate-200 text-slate-700' : 'bg-amber-100 text-amber-800']">
                    {{ flow.status === 'active' ? 'Activo' : flow.status === 'paused' ? 'Pausado' : 'Borrador' }}<span v-if="flow.version"> · v{{ flow.version }}</span>
                </span>
                <span v-if="!readonly" :class="['font-semibold', saveState === 'error' ? 'text-red-600' : 'text-gray-400']">{{ saveLabel }}</span>
                <span v-if="!readonly && unpublished && flow.version" class="text-amber-700 font-semibold">· hay cambios sin publicar</span>

                <div class="ml-auto flex flex-wrap items-center gap-1.5">
                    <template v-if="!readonly">
                        <button @click="undo" title="Deshacer (Ctrl+Z)" class="px-2.5 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50">↶</button>
                        <button @click="redo" title="Rehacer (Ctrl+Y)" class="px-2.5 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50">↷</button>
                        <button @click="showProblems = !showProblems" :class="['px-2.5 py-1.5 rounded-lg border font-bold', errors.length ? 'border-red-200 bg-red-50 text-red-700' : 'border-gray-200 text-emerald-700']">
                            {{ errors.length ? `${errors.length} por corregir` : '✓ Sin errores' }}<span v-if="warnings.length" class="text-amber-600"> · {{ warnings.length }} aviso(s)</span>
                        </button>
                        <button @click="showSettings = !showSettings" class="px-2.5 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 font-bold">⚙️ Ajustes</button>
                        <button @click="showVersions = !showVersions" class="px-2.5 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 font-bold">Versiones</button>
                        <Link :href="route('flows.runs.index', { flow: flow.id })" class="px-2.5 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 font-bold">Historial</Link>
                        <button @click="openTest" class="px-2.5 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 font-bold">▶ Probar con un contacto</button>
                        <button v-if="flow.version" @click="toggleActive" class="px-2.5 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 font-bold">{{ flow.status === 'active' ? 'Pausar' : 'Activar' }}</button>
                        <button @click="publish" :disabled="publishing" class="px-3 py-1.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white font-bold disabled:opacity-50">{{ publishing ? 'Publicando…' : 'Publicar' }}</button>
                    </template>
                    <template v-else>
                        <span class="text-emerald-800 font-bold">Viendo la ruta de la ejecución #{{ highlight.run }}<span v-if="highlight.version"> (versión {{ highlight.version }})</span></span>
                        <button @click="runId = highlight.run" class="px-2.5 py-1.5 rounded-lg border border-gray-200 font-bold">Detalle</button>
                        <Link :href="route('flows.edit', flow.id)" class="px-3 py-1.5 rounded-lg bg-blue-600 text-white font-bold">Volver al editor</Link>
                    </template>
                </div>
            </div>

            <div class="flex flex-1 min-h-0">
                <!-- Paleta -->
                <aside v-if="!readonly" class="w-52 shrink-0 bg-white border-r border-gray-200 overflow-y-auto p-3 space-y-4">
                    <div v-for="(items, group) in palette" :key="group">
                        <p class="text-[10px] font-extrabold uppercase tracking-wider text-gray-400 mb-1.5">{{ group === 'action' ? 'Acciones' : 'Lógica' }}</p>
                        <div class="space-y-1">
                            <div v-for="item in items" :key="item.type" draggable="true" @dragstart="onDragStart($event, item.type)" @click="addAtCenter(item.type)"
                                 class="flex items-center gap-2 px-2 py-1.5 rounded-lg border border-gray-100 hover:border-blue-300 hover:bg-blue-50/50 cursor-grab select-none">
                                <span :class="['h-6 w-6 rounded-md flex items-center justify-center text-white text-[12px]', META[item.type]?.color]">{{ META[item.type]?.icon }}</span>
                                <span class="font-semibold text-gray-700">{{ item.label }}</span>
                            </div>
                        </div>
                    </div>
                    <p class="text-[11px] text-gray-400 leading-snug">Arrastra o haz clic para agregar. Conecta los puntos azules con el siguiente paso. Ctrl+C / Ctrl+V copia, Supr elimina.</p>
                </aside>

                <!-- Lienzo -->
                <div ref="canvas" class="flex-1 relative bg-slate-50" @drop.prevent="onDrop" @dragover.prevent>
                    <VueFlow
                        v-model:nodes="nodes"
                        v-model:edges="edges"
                        :node-types="nodeTypes"
                        :default-edge-options="edgeStyle"
                        :is-valid-connection="isValidConnection"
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
                        <Background pattern-color="#cbd5e1" :gap="20" />
                        <Controls position="bottom-left" />
                        <MiniMap pannable zoomable position="bottom-right" class="!bg-white !rounded-xl !border !border-gray-200" />
                    </VueFlow>

                    <!-- Problemas -->
                    <div v-if="showProblems && (errors.length || warnings.length)" class="absolute top-3 left-3 w-80 max-h-[60%] overflow-y-auto bg-white rounded-2xl shadow-lg border border-gray-100 p-3 space-y-1.5 z-10">
                        <div class="flex justify-between items-center mb-1">
                            <p class="font-bold text-gray-900">Revisión del flujo</p>
                            <button @click="showProblems = false" class="text-gray-400">✕</button>
                        </div>
                        <button v-for="(e, i) in errors" :key="'e' + i" @click="e.node && centerNode(e.node)" class="block w-full text-left p-2 rounded-lg bg-red-50 text-red-800">{{ e.message }}</button>
                        <button v-for="(w, i) in warnings" :key="'w' + i" @click="w.node && centerNode(w.node)" class="block w-full text-left p-2 rounded-lg bg-amber-50 text-amber-900">{{ w.message }}</button>
                    </div>
                </div>

                <!-- Panel derecho -->
                <aside v-if="selected || showSettings || showVersions" class="w-80 shrink-0 bg-white border-l border-gray-200 overflow-y-auto p-4">
                    <template v-if="showVersions">
                        <div class="flex justify-between items-center mb-3">
                            <p class="font-bold text-gray-900 text-sm">Versiones publicadas</p>
                            <button @click="showVersions = false" class="text-gray-400">✕</button>
                        </div>
                        <div class="mb-3">
                            <label class="block font-bold text-gray-700 mb-1">Nota para la próxima publicación</label>
                            <input v-model="publishNote" :class="input" placeholder="Qué cambió" />
                        </div>
                        <p v-if="!versions.length" class="text-gray-500">Aún no se publica ninguna versión.</p>
                        <div v-for="v in versions" :key="v.id" class="py-2 border-t border-gray-100 flex justify-between gap-2">
                            <div>
                                <p class="font-bold text-gray-900">v{{ v.version }} <span v-if="v.current" class="text-emerald-600">· en uso</span></p>
                                <p class="text-gray-500">{{ v.at }}<span v-if="v.by"> · {{ v.by }}</span></p>
                                <p v-if="v.note" class="text-gray-600">{{ v.note }}</p>
                            </div>
                            <button v-if="!v.current" @click="restoreVersion(v)" class="text-blue-600 font-bold shrink-0">Restaurar</button>
                        </div>
                    </template>

                    <template v-else-if="showSettings && !selected">
                        <div class="flex justify-between items-center mb-3">
                            <p class="font-bold text-gray-900 text-sm">Ajustes del flujo</p>
                            <button @click="showSettings = false" class="text-gray-400">✕</button>
                        </div>
                        <fieldset :disabled="readonly" class="space-y-3">
                            <div>
                                <label class="block font-bold text-gray-700 mb-1">Descripción</label>
                                <textarea v-model="settings.description" rows="2" :class="input"></textarea>
                            </div>
                            <div>
                                <label class="block font-bold text-gray-700 mb-1">Una conversación puede entrar</label>
                                <select v-model="settings.reentry" :class="input">
                                    <option v-for="(l, k) in reentryLabels" :key="k" :value="k">{{ l }}</option>
                                </select>
                            </div>
                            <div v-if="settings.reentry === 'cooldown'">
                                <label class="block font-bold text-gray-700 mb-1">Minutos mínimos entre entradas</label>
                                <input v-model.number="settings.cooldown_minutes" type="number" min="1" :class="input" />
                            </div>
                            <label class="flex items-start gap-2">
                                <input type="checkbox" v-model="settings.pause_ai" class="rounded h-4 w-4 text-blue-600 mt-0.5" />
                                <span>Si el flujo responde un mensaje del cliente, la IA no responde ese mensaje</span>
                            </label>
                            <div class="bg-gray-50 rounded-xl p-3 text-gray-600 space-y-1">
                                <p class="font-bold text-gray-700">Límites de seguridad</p>
                                <p>Máximo {{ catalog.limits.max_messages_per_run }} mensajes por ejecución y {{ catalog.limits.max_messages_per_conversation_hour }} por conversación en una hora.</p>
                                <p>Un paso se puede repetir {{ catalog.limits.max_node_visits }} veces seguidas sin una espera.</p>
                            </div>
                        </fieldset>
                    </template>

                    <template v-else-if="selected">
                        <div class="flex justify-between items-center mb-3">
                            <p class="font-bold text-gray-900 text-sm">{{ META[selected.type]?.icon }} {{ catalog.types[selected.type]?.label }}</p>
                            <button @click="selectedId = null" class="text-gray-400">✕</button>
                        </div>
                        <NodeConfig :key="selected.id" :node="selected" :readonly="readonly" @remove="removeNode(selected.id)" @duplicate="duplicateNode(selected)" />
                    </template>
                </aside>
            </div>
        </div>

        <!-- Probar con un contacto -->
        <div v-if="testOpen" class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4" @click.self="testOpen = false">
            <div class="w-full max-w-md bg-white rounded-2xl shadow-xl p-5 space-y-3 text-xs">
                <div class="flex justify-between">
                    <p class="font-bold text-gray-900 text-sm">Probar con un contacto</p>
                    <button @click="testOpen = false" class="text-gray-400">✕</button>
                </div>
                <p class="text-gray-600">Corre el borrador ahora con la conversación elegida, sin esperar el disparador. Los mensajes se envían de verdad: usa tu propio número.</p>
                <input v-model="testQuery" :class="input" placeholder="Buscar por nombre o número" autofocus />
                <p v-if="testError" class="text-red-600">{{ testError }}</p>
                <div class="max-h-64 overflow-y-auto divide-y divide-gray-100">
                    <button v-for="c in testResults" :key="c.conversation_id" @click="runTest(c)" class="w-full text-left py-2 px-1 hover:bg-gray-50 flex justify-between">
                        <span><b>{{ c.name }}</b> <span class="text-gray-500">{{ c.phone }}</span></span>
                        <span class="text-gray-400">{{ c.estado }}</span>
                    </button>
                    <p v-if="!testResults.length" class="py-3 text-gray-500">Sin resultados.</p>
                </div>
            </div>
        </div>

        <datalist id="flow-templates"><option v-for="tpl in templates" :key="tpl.id" :value="tpl.name">{{ tpl.language }}</option></datalist>
        <RunDetail v-if="runId" :run-id="runId" :show-flow-link="!readonly" @close="runId = null" />
    </AuthenticatedLayout>
</template>
