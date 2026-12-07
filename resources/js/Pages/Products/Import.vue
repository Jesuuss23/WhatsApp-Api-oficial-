<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import axios from 'axios';
import { ArrowLeft, Download, FileSpreadsheet, Loader2, RotateCcw, Sparkles, Upload } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiField, UiSelect, UiStat, UiTable, UiTabs } from '@/Components/ui';
import { money } from '@/lib/format';

/**
 * Importar productos desde Excel en tres pasos: subir el archivo, revisar
 * columnas y filas (la IA propone las columnas) y ver el resultado.
 */
const props = defineProps({
    fields: { type: Array, default: () => [] },
    units: { type: Array, default: () => [] },
    states: { type: Array, default: () => [] },
    recent: { type: Array, default: () => [] },
});

const step = ref('upload'); // upload | review | running | done
const error = ref('');
const busy = ref(false);
const dragging = ref(false);
const fileInput = ref(null);

const data = ref(null); // respuesta de analizar / revisar
const mapping = reactive({});
const options = reactive({ unidad_medida: 'unidad', estado: 'activo', update_existing: true });
const selected = ref(new Set());
const filter = ref('all');
const shown = ref(100);
const result = ref(null);

const letter = (i) => (i < 26 ? String.fromCharCode(65 + i) : 'A' + String.fromCharCode(65 + i - 26));
const columnOptions = computed(() => [
    { value: null, label: '— No importar —' },
    ...(data.value?.headers ?? []).map((h, i) => ({ value: i, label: `${letter(i)} · ${h || '(sin título)'}` })),
]);
const aiColumns = computed(() => new Set(data.value?.ai?.used ? data.value.ai.columns ?? [] : []));

// ---- 1. Subir ----
async function upload(file) {
    if (!file) return;
    error.value = '';
    busy.value = true;
    const body = new FormData();
    body.append('file', file);
    try {
        const res = await axios.post(route('admin.products.import.analyze'), body);
        load(res.data, true);
        step.value = 'review';
    } catch (e) {
        error.value = e.response?.data?.message || e.response?.data?.errors?.file?.[0] || 'No se pudo leer el archivo.';
    } finally {
        busy.value = false;
        if (fileInput.value) fileInput.value.value = '';
    }
}
function onDrop(e) {
    dragging.value = false;
    upload(e.dataTransfer?.files?.[0]);
}

function load(payload, resetSelection) {
    data.value = payload;
    Object.keys(mapping).forEach((k) => delete mapping[k]);
    Object.assign(mapping, payload.mapping);
    if (resetSelection) {
        selected.value = new Set(payload.rows.filter((r) => r.action === 'create' || r.action === 'update').map((r) => r.index));
    } else {
        // Las filas que pasaron a tener errores se desmarcan; las que se corrigieron no se marcan solas.
        const errors = new Set(payload.rows.filter((r) => r.action === 'error' || r.action === 'skip').map((r) => r.index));
        selected.value = new Set([...selected.value].filter((i) => !errors.has(i)));
    }
    shown.value = 100;
}

// ---- 2. Revisar ----
let previewTimer = null;
let previewId = 0;
async function preview() {
    const id = ++previewId;
    busy.value = true;
    error.value = '';
    try {
        const res = await axios.post(route('admin.products.import.preview', data.value.id), { mapping: { ...mapping }, ...options });
        if (id === previewId) load(res.data, false);
    } catch (e) {
        if (id === previewId) error.value = e.response?.data?.message || 'No se pudo revisar el archivo.';
    } finally {
        if (id === previewId) busy.value = false;
    }
}
watch([() => ({ ...mapping }), () => ({ ...options })], () => {
    if (step.value !== 'review') return;
    clearTimeout(previewTimer);
    previewTimer = setTimeout(preview, 350);
}, { deep: true });

const used = computed(() => {
    const counts = {};
    Object.values(mapping).forEach((v) => v !== null && v !== undefined && (counts[v] = (counts[v] || 0) + 1));
    return counts;
});
const duplicated = (field) => mapping[field] !== null && mapping[field] !== undefined && used.value[mapping[field]] > 1;

const totals = computed(() => data.value?.totals ?? {});
const tabs = computed(() => [
    { value: 'all', label: 'Todas', count: totals.value.all || null },
    { value: 'create', label: 'Nuevos', count: totals.value.create || null },
    { value: 'update', label: 'Actualizan', count: totals.value.update || null },
    { value: 'skip', label: 'Ya existen', count: totals.value.skip || null },
    { value: 'error', label: 'Con errores', count: totals.value.error || null },
]);
const rows = computed(() => (data.value?.rows ?? []).filter((r) => filter.value === 'all' || r.action === filter.value));
const visibleRows = computed(() => rows.value.slice(0, shown.value));
const selectable = (r) => r.action === 'create' || r.action === 'update';
const selectableRows = computed(() => rows.value.filter(selectable));
const allSelected = computed(() => selectableRows.value.length > 0 && selectableRows.value.every((r) => selected.value.has(r.index)));
function toggle(r) {
    const next = new Set(selected.value);
    next.has(r.index) ? next.delete(r.index) : next.add(r.index);
    selected.value = next;
}
function toggleAll() {
    const next = new Set(selected.value);
    const on = !allSelected.value;
    selectableRows.value.forEach((r) => (on ? next.add(r.index) : next.delete(r.index)));
    selected.value = next;
}
const selectedCount = computed(() => (data.value?.rows ?? []).filter((r) => selectable(r) && selected.value.has(r.index)).length);

const actionBadge = {
    create: { tone: 'success', text: 'Nuevo' },
    update: { tone: 'info', text: 'Actualiza' },
    skip: { tone: 'neutral', text: 'Ya existe' },
    error: { tone: 'danger', text: 'Error' },
};
const unitLabel = (v) => props.units.find((u) => u.value === v)?.label ?? '—';
const stateLabel = (v) => props.states.find((s) => s.value === v)?.label ?? '—';

// ---- 3. Confirmar y esperar ----
let poll = null;
async function confirm() {
    if (!selectedCount.value) return;
    busy.value = true;
    error.value = '';
    const indexes = (data.value.rows ?? []).filter((r) => selectable(r) && selected.value.has(r.index)).map((r) => r.index);
    try {
        await axios.post(route('admin.products.import.confirm', data.value.id), { mapping: { ...mapping }, ...options, selected: indexes });
        step.value = 'running';
        watchProgress();
    } catch (e) {
        error.value = e.response?.data?.message || 'No se pudo iniciar la importación.';
    } finally {
        busy.value = false;
    }
}
function watchProgress() {
    clearTimeout(poll);
    poll = setTimeout(async () => {
        try {
            const res = await axios.get(route('admin.products.import.show', data.value.id));
            if (['done', 'failed'].includes(res.data.status)) {
                result.value = res.data;
                step.value = 'done';
                return;
            }
        } catch {
            /* se reintenta */
        }
        watchProgress();
    }, 1500);
}
onBeforeUnmount(() => {
    clearTimeout(poll);
    clearTimeout(previewTimer);
});

function restart() {
    step.value = 'upload';
    data.value = null;
    result.value = null;
    filter.value = 'all';
}

// ---- Archivos para descargar ----
function downloadCsv(name, header, lines) {
    const esc = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`;
    const csv = [header, ...lines].map((l) => l.map(esc).join(';')).join('\r\n');
    const url = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }));
    const a = Object.assign(document.createElement('a'), { href: url, download: name });
    a.click();
    URL.revokeObjectURL(url);
}
const downloadTemplate = () =>
    downloadCsv('plantilla-productos.csv', props.fields.map((f) => f.label), [['CUY-001', 'Carnes', 'Cuy entero', '1 unidad (800 g)', 'unidad', '45.00', 'Pelado y limpio', 'activo']]);
const downloadRejected = () =>
    downloadCsv('productos-rechazados.csv', ['Fila', 'SKU', 'Producto', 'Motivo'], (result.value?.report?.rejected ?? []).map((r) => [r.fila, r.sku, r.nombre, r.motivo]));

const statusText = { draft: 'Sin confirmar', queued: 'En cola', running: 'Importando', done: 'Terminada', failed: 'Falló' };
</script>

<template>
    <AuthenticatedLayout title="Importar productos">
        <PageHeader title="Importar productos desde Excel" description="Sube tu lista de productos. La IA reconoce las columnas y tú eliges qué entra antes de guardar.">
            <UiButton :href="route('admin.products.index')" variant="ghost" :icon="ArrowLeft">Productos</UiButton>
        </PageHeader>

        <UiAlert v-if="error" tone="danger" class="mb-4">{{ error }}</UiAlert>

        <!-- 1. Subir -->
        <template v-if="step === 'upload'">
            <UiCard>
                <label
                    :class="['flex cursor-pointer flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed px-6 py-12 text-center transition-colors', dragging ? 'border-primary bg-primary-soft/40' : 'border-line hover:border-primary/60']"
                    @dragover.prevent="dragging = true"
                    @dragleave.prevent="dragging = false"
                    @drop.prevent="onDrop"
                >
                    <Loader2 v-if="busy" class="h-8 w-8 animate-spin text-primary" />
                    <FileSpreadsheet v-else class="h-8 w-8 text-primary" />
                    <span class="text-sm font-medium text-fg">{{ busy ? 'Leyendo el archivo y reconociendo columnas…' : 'Arrastra aquí tu Excel o haz clic para elegirlo' }}</span>
                    <span class="text-xs text-fg-subtle">.xlsx, .xls, .ods o .csv · hasta 5 MB y 2000 productos · la primera fila debe tener los títulos</span>
                    <input ref="fileInput" type="file" class="sr-only" accept=".xlsx,.xls,.ods,.csv" :disabled="busy" @change="upload($event.target.files[0])" />
                </label>
                <div class="mt-4 flex flex-wrap items-center justify-between gap-3 text-xs text-fg-subtle">
                    <span>Campos: {{ fields.map((f) => f.label).join(', ') }}. No hace falta que tus títulos se llamen igual.</span>
                    <UiButton size="sm" variant="ghost" :icon="Download" @click="downloadTemplate">Descargar plantilla</UiButton>
                </div>
            </UiCard>

            <UiCard v-if="recent.length" title="Importaciones recientes" class="mt-4" :padded="false">
                <ul class="divide-y divide-line">
                    <li v-for="r in recent" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                        <span class="min-w-0 truncate text-fg">{{ r.filename }} <span class="text-xs text-fg-subtle">· {{ r.user?.nombre || '—' }} · {{ new Date(r.created_at).toLocaleString('es-PE') }}</span></span>
                        <span class="flex items-center gap-2 text-xs text-fg-muted">
                            <template v-if="r.report && r.status === 'done'">{{ r.report.created }} nuevos · {{ r.report.updated }} actualizados · {{ r.report.rejected?.length || 0 }} rechazados</template>
                            <UiBadge size="xs" :tone="r.status === 'done' ? 'success' : r.status === 'failed' ? 'danger' : 'neutral'">{{ statusText[r.status] || r.status }}</UiBadge>
                        </span>
                    </li>
                </ul>
            </UiCard>
        </template>

        <!-- 2. Revisar -->
        <template v-else-if="step === 'review' && data">
            <UiCard :title="`Columnas de «${data.filename}»`">
                <UiAlert v-if="data.ai?.used" tone="info" class="mb-4">
                    <span class="inline-flex items-center gap-1 font-medium text-fg"><Sparkles class="h-3.5 w-3.5" /> La IA eligió las columnas marcadas.</span>
                    Revisa que estén bien antes de importar.<template v-if="data.ai.notes"> {{ data.ai.notes }}</template>
                </UiAlert>
                <UiAlert v-else-if="data.ai?.reason" tone="warning" class="mb-4">{{ data.ai.reason }}</UiAlert>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <UiField v-for="f in fields" :key="f.value" :label="f.label" :required="['sku', 'nombre', 'precio'].includes(f.value)" :error="duplicated(f.value) ? 'Esa columna ya está en otro campo' : null">
                        <template #aside>
                            <span v-if="aiColumns.has(f.value) && mapping[f.value] !== null" class="inline-flex items-center gap-0.5 text-2xs font-medium text-accent" title="Elegida por la IA"><Sparkles class="h-3 w-3" /> IA</span>
                        </template>
                        <UiSelect v-model="mapping[f.value]" size="sm" :options="columnOptions" />
                    </UiField>
                </div>

                <div class="mt-4 grid gap-3 border-t border-line pt-4 sm:grid-cols-3">
                    <UiField v-if="mapping.unidad_medida === null || mapping.unidad_medida === undefined" label="Unidad para todos (no hay columna)">
                        <UiSelect v-model="options.unidad_medida" size="sm" :options="units" />
                    </UiField>
                    <UiField label="Estado si la celda está vacía">
                        <UiSelect v-model="options.estado" size="sm" :options="states" />
                    </UiField>
                    <label class="flex items-center gap-2 self-end pb-2 text-sm text-fg">
                        <input v-model="options.update_existing" type="checkbox" class="ui-checkbox" />
                        Actualizar los productos que ya existen (mismo SKU)
                    </label>
                </div>
            </UiCard>

            <UiCard class="mt-4" :padded="false">
                <div class="flex flex-col gap-3 border-b border-line p-4 sm:flex-row sm:items-center sm:justify-between">
                    <UiTabs v-model="filter" :options="tabs" size="sm" />
                    <span class="flex items-center gap-2 text-xs text-fg-subtle">
                        <Loader2 v-if="busy" class="h-3.5 w-3.5 animate-spin" />
                        {{ selectedCount }} marcados para importar
                    </span>
                </div>
                <div class="overflow-x-auto">
                    <UiTable>
                        <thead>
                            <tr>
                                <th class="w-8"><input type="checkbox" class="ui-checkbox" :checked="allSelected" :disabled="!selectableRows.length" aria-label="Marcar todos" @change="toggleAll" /></th>
                                <th>Fila</th><th>SKU</th><th>Producto</th><th>Presentación</th><th>Unidad</th><th class="text-right">Precio</th><th>Estado</th><th>Resultado</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in visibleRows" :key="r.index" :class="!selectable(r) && 'opacity-70'">
                                <td><input type="checkbox" class="ui-checkbox" :checked="selected.has(r.index)" :disabled="!selectable(r)" :aria-label="`Importar fila ${r.n}`" @change="toggle(r)" /></td>
                                <td class="tabular-nums text-fg-subtle">{{ r.n }}</td>
                                <td class="whitespace-nowrap font-mono text-xs">{{ r.data.sku || '—' }}</td>
                                <td>
                                    <p class="font-medium text-fg">{{ r.data.nombre || '—' }}</p>
                                    <p v-if="r.data.categoria" class="text-xs text-fg-subtle">{{ r.data.categoria }}</p>
                                </td>
                                <td class="text-fg-muted">{{ r.data.presentacion || '—' }}</td>
                                <td class="whitespace-nowrap text-fg-muted">{{ unitLabel(r.data.unidad_medida) }}</td>
                                <td class="whitespace-nowrap text-right tabular-nums">
                                    {{ r.data.precio === null ? '—' : money(r.data.precio) }}
                                    <p v-if="r.current && r.current.precio !== r.data.precio" class="text-2xs text-fg-subtle">antes {{ money(r.current.precio) }}</p>
                                </td>
                                <td class="whitespace-nowrap text-fg-muted">{{ stateLabel(r.data.estado) }}</td>
                                <td class="min-w-[12rem]">
                                    <UiBadge :tone="actionBadge[r.action].tone" size="xs">{{ actionBadge[r.action].text }}</UiBadge>
                                    <p v-for="(e, i) in r.errors" :key="i" class="mt-0.5 text-xs text-danger">{{ e }}</p>
                                </td>
                            </tr>
                        </tbody>
                    </UiTable>
                </div>
                <div v-if="rows.length > shown" class="border-t border-line p-3 text-center">
                    <UiButton size="sm" variant="ghost" @click="shown += 200">Mostrar más ({{ rows.length - shown }} restantes)</UiButton>
                </div>
            </UiCard>

            <div class="sticky bottom-0 mt-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 py-3 backdrop-blur">
                <UiButton variant="ghost" :icon="RotateCcw" @click="restart">Otro archivo</UiButton>
                <UiButton variant="primary" :icon="Upload" :loading="busy" :disabled="!selectedCount" @click="confirm">
                    Importar {{ selectedCount }} producto{{ selectedCount === 1 ? '' : 's' }}
                </UiButton>
            </div>
        </template>

        <!-- 3. Importando -->
        <UiCard v-else-if="step === 'running'">
            <div class="flex flex-col items-center gap-3 py-12 text-center">
                <Loader2 class="h-8 w-8 animate-spin text-primary" />
                <p class="text-sm font-medium text-fg">Guardando los productos…</p>
                <p class="text-xs text-fg-subtle">Puedes salir de esta pantalla: la importación sigue en segundo plano.</p>
            </div>
        </UiCard>

        <!-- 4. Resultado -->
        <template v-else-if="step === 'done' && result">
            <UiAlert v-if="result.status === 'failed'" tone="danger" title="La importación no terminó">{{ result.report?.error || 'Revisa el archivo e inténtalo otra vez.' }}</UiAlert>
            <template v-else>
                <div class="grid gap-3 sm:grid-cols-4">
                    <UiStat label="Nuevos" :value="result.report.created" />
                    <UiStat label="Actualizados" :value="result.report.updated" />
                    <UiStat label="No marcados o ya existentes" :value="result.report.skipped" />
                    <UiStat label="Rechazados" :value="result.report.rejected.length" />
                </div>
                <UiCard v-if="result.report.rejected.length" title="Filas rechazadas" class="mt-4" :padded="false">
                    <template #actions><UiButton size="sm" variant="ghost" :icon="Download" @click="downloadRejected">Descargar</UiButton></template>
                    <UiTable>
                        <thead><tr><th>Fila</th><th>SKU</th><th>Producto</th><th>Motivo</th></tr></thead>
                        <tbody>
                            <tr v-for="(r, i) in result.report.rejected" :key="i">
                                <td class="tabular-nums">{{ r.fila }}</td><td class="font-mono text-xs">{{ r.sku || '—' }}</td><td>{{ r.nombre || '—' }}</td><td class="text-danger">{{ r.motivo }}</td>
                            </tr>
                        </tbody>
                    </UiTable>
                </UiCard>
            </template>
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <UiButton variant="ghost" :icon="RotateCcw" @click="restart">Importar otro archivo</UiButton>
                <UiButton :href="route('admin.products.index')" variant="primary">Ver productos</UiButton>
            </div>
        </template>
    </AuthenticatedLayout>
</template>
