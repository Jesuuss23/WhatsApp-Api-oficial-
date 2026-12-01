<script setup>
import { computed, reactive, ref, watch } from 'vue';
import axios from 'axios';
import { CheckCircle2, FlaskConical, Pencil, Play, Plus, Trash2, XCircle } from 'lucide-vue-next';
import { UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiEmpty, UiField, UiInput, UiModal, UiTextarea } from '@/Components/ui';

const props = defineProps({
    cases: { type: Array, default: () => [] },
    latestRun: { type: Object, default: null },
    tools: { type: Array, default: () => [] },
    sections: { type: Object, required: true },
});
const emit = defineEmits(['run-finished']);

const list = ref([...props.cases]);
const run = ref(props.latestRun);
const runSnapshot = ref(props.latestRun ? JSON.stringify(props.sections) : null);
const results = ref(Object.fromEntries((props.latestRun?.results || []).map((r) => [r.case_id, r])));
const running = ref(false);
const progress = ref({ done: 0, total: 0 });
const error = ref(null);

const active = computed(() => list.value.filter((c) => c.is_active));
const stale = computed(() => run.value && runSnapshot.value !== JSON.stringify(props.sections));
watch(stale, (v) => v && emit('run-finished', null));

async function runAll() {
    if (running.value || !active.value.length) return;
    running.value = true;
    error.value = null;
    results.value = {};
    progress.value = { done: 0, total: active.value.length };
    const snapshot = JSON.stringify(props.sections);
    try {
        for (const c of active.value) {
            try {
                const { data } = await axios.post(route('ai-tests.run', c.id), { sections: props.sections });
                results.value[c.id] = data;
            } catch (e) {
                results.value[c.id] = { case_id: c.id, passed: false, failures: [e.response?.data?.message || 'No se pudo correr.'], replies: [], tools: [] };
            }
            progress.value.done++;
        }
        const { data } = await axios.post(route('ai-tests.finalize'), { sections: props.sections });
        run.value = data;
        runSnapshot.value = snapshot;
        emit('run-finished', data);
    } catch (e) {
        error.value = e.response?.data?.message || 'No se pudo cerrar la prueba.';
    } finally {
        running.value = false;
    }
}

// ---------------------------------------------------------------------
// Editor de casos
// ---------------------------------------------------------------------
const editing = ref(null);
const saving = ref(false);
const formErrors = ref({});
const blank = () => ({ id: null, name: '', turnsText: '', expect: { tools_called: [], tools_not_called: [], contains: '', not_contains: '', max_chars: 450 }, is_active: true });
const draft = reactive(blank());

function openEditor(c = null) {
    Object.assign(draft, blank());
    if (c) {
        Object.assign(draft, {
            id: c.id,
            name: c.name,
            turnsText: c.turns.join('\n'),
            expect: { ...c.expect, contains: (c.expect.contains || []).join(', '), not_contains: (c.expect.not_contains || []).join(', ') },
            is_active: c.is_active,
        });
    }
    formErrors.value = {};
    editing.value = true;
}

const splitList = (s) => String(s || '').split(',').map((x) => x.trim()).filter(Boolean);

async function save() {
    saving.value = true;
    formErrors.value = {};
    const payload = {
        name: draft.name,
        turns: draft.turnsText.split('\n').map((t) => t.trim()).filter(Boolean),
        expect: {
            tools_called: draft.expect.tools_called,
            tools_not_called: draft.expect.tools_not_called,
            contains: splitList(draft.expect.contains),
            not_contains: splitList(draft.expect.not_contains),
            max_chars: draft.expect.max_chars || null,
        },
        is_active: draft.is_active,
    };
    try {
        const { data } = draft.id
            ? await axios.put(route('ai-tests.update', draft.id), payload)
            : await axios.post(route('ai-tests.store'), payload);
        const i = list.value.findIndex((c) => c.id === data.id);
        i >= 0 ? (list.value[i] = data) : list.value.push(data);
        editing.value = null;
        run.value = null;
        emit('run-finished', null);
    } catch (e) {
        formErrors.value = e.response?.data?.errors || { name: [e.response?.data?.message || 'No se pudo guardar.'] };
    } finally {
        saving.value = false;
    }
}

async function remove(c) {
    if (!confirm(`¿Eliminar la conversación de prueba «${c.name}»?`)) return;
    await axios.delete(route('ai-tests.destroy', c.id));
    list.value = list.value.filter((x) => x.id !== c.id);
    delete results.value[c.id];
    run.value = null;
    emit('run-finished', null);
}

async function loadExamples() {
    const { data } = await axios.post(route('ai-tests.examples'));
    list.value = data;
}

function toggleTool(listName, tool) {
    const arr = draft.expect[listName];
    const i = arr.indexOf(tool);
    i >= 0 ? arr.splice(i, 1) : arr.push(tool);
}

const expectSummary = (c) => [
    ...(c.expect.tools_called || []).map((t) => `usa ${t}`),
    ...(c.expect.tools_not_called || []).map((t) => `no usa ${t}`),
    ...(c.expect.contains || []).map((t) => `dice «${t}»`),
    ...(c.expect.not_contains || []).map((t) => `no dice «${t}»`),
    ...(c.expect.max_chars ? [`máx. ${c.expect.max_chars} caracteres`] : []),
].join(' · ');
</script>

<template>
    <UiCard title="Conversaciones de prueba" description="Se corren con el texto del editor antes de publicar: si una falla, se avisa antes de guardar.">
        <template #actions>
            <UiBadge v-if="run && !stale" :tone="run.ok ? 'success' : 'danger'" size="xs">
                {{ run.ok ? `Pasan ${run.passed} de ${run.passed + run.failed}` : `Fallan ${run.failed} de ${run.passed + run.failed}` }}
            </UiBadge>
            <UiBadge v-else-if="active.length" tone="warning" size="xs" dot>{{ stale ? 'El prompt cambió: vuelve a probar' : 'Sin probar' }}</UiBadge>
            <UiButton size="sm" :icon="Plus" variant="ghost" @click="openEditor()">Nueva</UiButton>
        </template>

        <UiEmpty v-if="!list.length" compact :icon="FlaskConical" title="Sin conversaciones de prueba" description="Arma casos típicos (precio, delivery, ya pagué, cliente molesto) para que un cambio de prompt no rompa lo que ya funcionaba.">
            <UiButton size="sm" @click="loadExamples">Cargar 4 ejemplos</UiButton>
        </UiEmpty>

        <ul v-else class="divide-y divide-line">
            <li v-for="c in list" :key="c.id" class="py-3 first:pt-0">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="flex items-center gap-2 text-sm font-medium text-fg">
                            <CheckCircle2 v-if="results[c.id]?.passed && !stale" class="h-4 w-4 shrink-0 text-success" />
                            <XCircle v-else-if="results[c.id] && !stale" class="h-4 w-4 shrink-0 text-danger" />
                            <span class="truncate">{{ c.name }}</span>
                            <UiBadge v-if="!c.is_active" size="xs">Pausada</UiBadge>
                        </p>
                        <p class="truncate text-xs text-fg-subtle">“{{ c.turns.join(' → ') }}”</p>
                        <p class="text-2xs text-fg-subtle">{{ expectSummary(c) || 'Solo que responda' }}</p>
                    </div>
                    <div class="flex shrink-0 gap-1">
                        <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openEditor(c)" />
                        <UiButton size="xs" variant="ghost" icon-only :icon="Trash2" aria-label="Eliminar" @click="remove(c)" />
                    </div>
                </div>
                <div v-if="results[c.id] && !stale && (!results[c.id].passed || results[c.id].replies?.length)" class="mt-2 space-y-1 rounded-lg bg-subtle/60 p-2 text-xs">
                    <p v-for="(f, i) in results[c.id].failures" :key="'f' + i" class="font-medium text-danger">{{ f }}</p>
                    <p v-for="(r, i) in results[c.id].replies" :key="'r' + i" class="whitespace-pre-wrap text-fg-muted"><span class="font-medium text-fg">IA:</span> {{ r }}</p>
                    <p v-if="results[c.id].tools?.length" class="text-2xs text-fg-subtle">Herramientas: {{ results[c.id].tools.join(', ') }}</p>
                </div>
            </li>
        </ul>

        <UiAlert v-if="error" tone="danger" class="mt-3">{{ error }}</UiAlert>

        <template v-if="list.length" #footer>
            <span v-if="running" class="mr-auto text-xs tabular-nums text-fg-subtle">Probando {{ progress.done }} de {{ progress.total }}…</span>
            <span v-else-if="run && !stale" class="mr-auto text-xs text-fg-subtle">Última prueba {{ run.created_at }} · US$ {{ Number(run.cost).toFixed(4) }}</span>
            <UiButton :icon="Play" :loading="running" :disabled="!active.length" @click="runAll">Probar el texto del editor</UiButton>
        </template>

        <UiModal :show="!!editing" :title="draft.id ? 'Editar conversación de prueba' : 'Nueva conversación de prueba'" size="lg" @close="editing = null">
            <div class="space-y-4">
                <UiField label="Nombre" :error="formErrors.name?.[0]"><UiInput v-model="draft.name" maxlength="120" placeholder="Ej.: Pide delivery a un distrito sin cobertura" /></UiField>
                <UiField label="Mensajes del cliente" hint="Uno por línea, en orden. La IA responde a cada uno." :error="formErrors.turns?.[0] || formErrors['turns.0']?.[0]">
                    <UiTextarea v-model="draft.turnsText" rows="3" placeholder="hola&#10;cuánto cuesta el cuy entero?" />
                </UiField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <UiField label="Debe usar">
                        <div class="flex flex-wrap gap-1">
                            <button v-for="t in tools" :key="t.value" type="button" :class="['rounded-md border px-2 py-0.5 text-2xs', draft.expect.tools_called.includes(t.value) ? 'border-success bg-success-soft text-success' : 'border-line text-fg-muted hover:bg-subtle']" @click="toggleTool('tools_called', t.value)">{{ t.label }}</button>
                        </div>
                    </UiField>
                    <UiField label="No debe usar">
                        <div class="flex flex-wrap gap-1">
                            <button v-for="t in tools" :key="t.value" type="button" :class="['rounded-md border px-2 py-0.5 text-2xs', draft.expect.tools_not_called.includes(t.value) ? 'border-danger bg-danger-soft text-danger' : 'border-line text-fg-muted hover:bg-subtle']" @click="toggleTool('tools_not_called', t.value)">{{ t.label }}</button>
                        </div>
                    </UiField>
                    <UiField label="La última respuesta debe decir" hint="Separado por comas. No distingue tildes ni mayúsculas."><UiInput v-model="draft.expect.contains" placeholder="Yape, S/" /></UiField>
                    <UiField label="Nunca debe decir" hint="Separado por comas."><UiInput v-model="draft.expect.not_contains" placeholder="validado, aprobado" /></UiField>
                    <UiField label="Máximo de caracteres por respuesta" :error="formErrors['expect.max_chars']?.[0]"><UiInput v-model.number="draft.expect.max_chars" type="number" min="50" max="4000" placeholder="Sin límite" /></UiField>
                    <div class="flex items-end pb-2"><UiCheckbox v-model="draft.is_active" label="Activa (se corre antes de publicar)" /></div>
                </div>
            </div>
            <template #footer>
                <UiButton variant="ghost" @click="editing = null">Cancelar</UiButton>
                <UiButton variant="primary" :loading="saving" @click="save">Guardar</UiButton>
            </template>
        </UiModal>
    </UiCard>
</template>
