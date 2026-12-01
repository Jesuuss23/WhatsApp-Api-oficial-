<script setup>
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Target, Trash2, X } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSelect, UiTag } from '@/Components/ui';

defineProps({ rules: Array, tags: Array });

const open = ref(false);
const editing = ref(null);
const blank = () => [{ palabra_clave: '', tipo_coincidencia: 'contains' }];
const form = useForm({ tag_id: null, disparador: 'both', keywords: blank() });
const triggers = { incoming: 'Mensajes del cliente', outgoing: 'Mensajes del equipo', both: 'Todos los mensajes' };

function create() {
    editing.value = null;
    form.reset();
    form.keywords = blank();
    open.value = true;
}
function edit(rule) {
    editing.value = rule;
    form.tag_id = rule.tag_id;
    form.disparador = rule.disparador;
    form.keywords = rule.keywords.map((k) => ({ palabra_clave: k.palabra_clave, tipo_coincidencia: k.tipo_coincidencia }));
    open.value = true;
}
function save() {
    const done = { onSuccess: () => (open.value = false) };
    editing.value ? form.put(route('admin.tag-rules.update', editing.value.id), done) : form.post(route('admin.tag-rules.store'), done);
}
function remove(rule) {
    if (confirm('¿Eliminar esta regla?')) router.delete(route('admin.tag-rules.destroy', rule.id));
}
</script>

<template>
    <AuthenticatedLayout title="Reglas de etiquetas">
        <PageHeader title="Reglas de etiquetas" description="Pone una etiqueta sola cuando un mensaje contiene ciertas palabras.">
            <UiButton variant="primary" :icon="Plus" @click="create">Nueva regla</UiButton>
        </PageHeader>

        <UiCard flush>
            <ul v-if="rules.length" class="divide-y divide-line">
                <li v-for="rule in rules" :key="rule.id" class="flex items-start gap-4 px-5 py-4">
                    <div class="min-w-0 flex-1 space-y-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <UiTag :color="rule.tag?.color_hex || '#94a3b8'">{{ rule.tag?.nombre || 'Etiqueta' }}</UiTag>
                            <span class="text-xs text-fg-subtle">{{ triggers[rule.disparador] }}</span>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <UiBadge v-for="kw in rule.keywords" :key="kw.id">
                                {{ kw.palabra_clave }} <span class="text-fg-subtle">· {{ kw.tipo_coincidencia === 'exact' ? 'exacta' : 'contiene' }}</span>
                            </UiBadge>
                        </div>
                    </div>
                    <UiButton size="sm" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="edit(rule)" />
                    <UiButton size="sm" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="remove(rule)" />
                </li>
            </ul>
            <UiEmpty v-else :icon="Target" title="Sin reglas" description="Ejemplo: si el cliente escribe “mayor” o “docena”, ponerle la etiqueta Mayorista." />
        </UiCard>

        <UiModal :show="open" :title="editing ? 'Editar regla' : 'Nueva regla'" size="md" @close="open = false">
            <div class="space-y-4">
                <UiField label="Etiqueta" :error="form.errors.tag_id">
                    <UiSelect v-model="form.tag_id" placeholder="Seleccionar etiqueta">
                        <option v-for="t in tags" :key="t.id" :value="t.id">{{ t.nombre }}</option>
                    </UiSelect>
                </UiField>
                <UiField label="Revisar" :error="form.errors.disparador">
                    <UiSelect v-model="form.disparador" :options="Object.entries(triggers).map(([value, label]) => ({ value, label }))" />
                </UiField>
                <UiField label="Palabras clave" :error="form.errors.keywords">
                    <div class="space-y-2">
                        <div v-for="(kw, i) in form.keywords" :key="i" class="flex gap-2">
                            <UiInput v-model="kw.palabra_clave" placeholder="Palabra o frase" class="flex-1" />
                            <UiSelect v-model="kw.tipo_coincidencia" class="w-32" :options="[{ value: 'contains', label: 'Contiene' }, { value: 'exact', label: 'Exacta' }]" />
                            <UiButton variant="ghost" icon-only :icon="X" aria-label="Quitar" :disabled="form.keywords.length === 1" @click="form.keywords.splice(i, 1)" />
                        </div>
                        <UiButton size="sm" variant="ghost" :icon="Plus" @click="form.keywords.push({ palabra_clave: '', tipo_coincidencia: 'contains' })">Agregar palabra</UiButton>
                    </div>
                </UiField>
            </div>
            <template #footer>
                <UiButton @click="open = false">Cancelar</UiButton>
                <UiButton variant="primary" :loading="form.processing" @click="save">Guardar</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
