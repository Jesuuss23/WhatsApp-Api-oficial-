<script setup>
import { computed, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { AlertTriangle, RefreshCw } from 'lucide-vue-next';
import { UiButton, UiField, UiInput } from '@/Components/ui';
import WhatsAppPreview from '@/Components/Messaging/WhatsAppPreview.vue';

/**
 * Elegir una plantilla de Meta y completar sus datos ({{1}}, {{2}}…) con texto fijo o {llaves}.
 * v-model: { name, language, params: [], header_url }
 */
const model = defineModel({ type: Object, required: true });
const props = defineProps({
    templates: { type: Array, default: () => [] },
    vars: { type: Object, default: () => ({}) },
    sample: { type: Object, default: () => ({}) },
    errors: { type: Object, default: () => ({}) },
    errorKey: { type: String, default: 'template' },
    optional: { type: Boolean, default: false },
    showPreview: { type: Boolean, default: true },
});

const keyOf = (t) => `${t.name}|${t.language}`;
const selected = computed({
    get: () => (model.value.name ? `${model.value.name}|${model.value.language || 'es'}` : null),
    set: (v) => {
        const [name, language] = v ? v.split('|') : [null, null];
        model.value.name = name;
        model.value.language = language;
    },
});
const template = computed(() => props.templates.find((t) => keyOf(t) === selected.value) || null);
const options = computed(() => props.templates.map((t) => ({
    value: keyOf(t),
    label: `${t.name} · ${t.language}${t.category ? ' · ' + t.category.toLowerCase() : ''}${t.usable ? '' : ' (no disponible)'}`,
    disabled: !t.usable,
})));
const needed = computed(() => (template.value ? template.value.header_params + template.value.body_params : 0));
const needsMedia = computed(() => ['IMAGE', 'VIDEO', 'DOCUMENT'].includes(template.value?.header_format));
const mediaLabel = computed(() => ({ IMAGE: 'imagen', VIDEO: 'video', DOCUMENT: 'documento' })[template.value?.header_format] || 'archivo');

watch(needed, (n) => {
    const params = [...(model.value.params || [])];
    while (params.length < n) params.push('');
    model.value.params = params.slice(0, Math.max(n, 0));
}, { immediate: true });

const labelFor = (i) => (template.value && i < template.value.header_params ? `Cabecera {{${i + 1}}}` : `Dato {{${i + 1 - (template.value?.header_params || 0)}}}`);

const render = (text) => String(text || '').replace(/\{([a-z_]+)\}/g, (m, k) => (k in props.sample ? props.sample[k] : m));
const fill = (text, values) => String(text || '').replace(/\{\{\s*(\d+)\s*\}\}/g, (m, n) => values[Number(n) - 1] || m);
const preview = computed(() => {
    const t = template.value;
    if (!t) return null;
    const values = (model.value.params || []).map(render);
    const head = values.slice(0, t.header_params);
    const body = values.slice(t.header_params);
    return {
        header: t.header_format === 'TEXT' ? fill(t.header_text, head) : null,
        media: needsMedia.value ? mediaLabel.value : null,
        body: fill(t.body, body),
        footer: t.footer,
        buttons: (t.buttons || []).map((b) => b.text),
    };
});

function sync() {
    router.post(route('whatsapp-templates.sync'), {}, { preserveScroll: true, preserveState: true });
}
const firstEmpty = () => {
    const i = (model.value.params || []).findIndex((p) => !String(p || '').trim());
    return i === -1 ? model.value.params.length - 1 : i;
};
const insertVar = (i, key) => {
    model.value.params[i] = `${model.value.params[i] || ''}{${key}}`;
};
</script>

<template>
    <div class="space-y-3">
        <div v-if="!templates.length" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed border-line p-3 text-sm text-fg-muted">
            <span>Todavía no se leyeron las plantillas de Meta.</span>
            <UiButton size="xs" :icon="RefreshCw" @click="sync">Traer plantillas</UiButton>
        </div>
        <template v-else>
            <UiField label="Plantilla de Meta" :error="errors[`${errorKey}.name`] || errors.template_name">
                <div class="flex gap-2">
                    <select v-model="selected" class="ui-input pr-8" :class="(errors[`${errorKey}.name`] || errors.template_name) && 'ui-input-error'">
                        <option :value="null">{{ optional ? 'Sin plantilla (fuera de las 24 h no se envía)' : 'Elige una plantilla' }}</option>
                        <option v-for="o in options" :key="o.value" :value="o.value" :disabled="o.disabled">{{ o.label }}</option>
                    </select>
                    <UiButton variant="ghost" icon-only :icon="RefreshCw" aria-label="Actualizar plantillas desde Meta" title="Actualizar plantillas desde Meta" @click="sync" />
                </div>
            </UiField>
            <p v-if="template && !template.usable" class="flex items-start gap-1.5 text-xs text-warning">
                <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ template.reason }}
            </p>

            <UiField v-if="needsMedia" :label="`Enlace de la ${mediaLabel} de cabecera`" hint="Debe ser https y de acceso público." :error="errors[`${errorKey}.header_url`] || errors.header_url">
                <UiInput v-model="model.header_url" type="url" placeholder="https://..." />
            </UiField>

            <p v-if="needed" class="text-xs text-fg-subtle">
                Completa cada dato con texto fijo o con:
                <button v-for="(label, key) in vars" :key="key" type="button" class="mx-0.5 rounded bg-subtle px-1.5 py-0.5 text-2xs text-fg-muted hover:bg-primary-soft hover:text-primary" :title="`Agregar ${label} al primer dato vacío`" @click="insertVar(firstEmpty(), key)">{{ '{' + key + '}' }}</button>
            </p>
            <div v-if="needed" class="grid gap-3 sm:grid-cols-2">
                <UiField v-for="(p, i) in model.params" :key="i" :label="labelFor(i)">
                    <UiInput v-model="model.params[i]" :placeholder="Object.keys(vars)[0] ? `{${Object.keys(vars)[0]}} o texto fijo` : 'Texto'" />
                </UiField>
            </div>

            <WhatsAppPreview v-if="showPreview && preview" v-bind="preview" />
        </template>
    </div>
</template>
