<script setup>
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Tags, Trash2, Users } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal } from '@/Components/ui';

defineProps({ tags: Array });

const open = ref(false);
const editing = ref(null);
const form = useForm({ nombre: '', color_hex: '#0ea5e9' });
const colors = ['#0ea5e9', '#22c55e', '#eab308', '#f97316', '#ef4444', '#a855f7', '#14b8a6', '#64748b', '#ec4899', '#84cc16'];

function create() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    open.value = true;
}
function edit(tag) {
    editing.value = tag;
    form.nombre = tag.nombre;
    form.color_hex = tag.color_hex;
    open.value = true;
}
function submit() {
    const done = { onSuccess: () => (open.value = false) };
    editing.value ? form.put(route('tags.update', editing.value.id), done) : form.post(route('tags.store'), done);
}
function remove(tag) {
    if (confirm(`¿Eliminar la etiqueta “${tag.nombre}”? Se quitará de todos los clientes.`)) router.delete(route('tags.destroy', tag.id));
}
</script>

<template>
    <AuthenticatedLayout title="Etiquetas">
        <PageHeader title="Etiquetas" description="Agrupa a tus clientes para filtrarlos en la bandeja y disparar flujos.">
            <UiButton variant="primary" :icon="Plus" @click="create">Nueva etiqueta</UiButton>
        </PageHeader>

        <div v-if="tags.length" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <UiCard v-for="tag in tags" :key="tag.id" :padded="false" class="group">
                <div class="flex items-center gap-3 p-4">
                    <span class="h-9 w-9 shrink-0 rounded-lg" :style="{ backgroundColor: tag.color_hex + '33', boxShadow: `inset 0 0 0 2px ${tag.color_hex}` }" />
                    <Link :href="route('tags.show', tag.id)" class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-fg hover:underline">{{ tag.nombre }}</p>
                        <p class="flex items-center gap-1 text-xs text-fg-subtle"><Users class="h-3 w-3" /> {{ tag.contacts_count }} clientes</p>
                    </Link>
                    <UiButton size="sm" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="edit(tag)" />
                    <UiButton size="sm" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="remove(tag)" />
                </div>
            </UiCard>
        </div>
        <UiCard v-else><UiEmpty :icon="Tags" title="Aún no hay etiquetas" description="Crea la primera, por ejemplo “Mayorista” o “Reclamo”." /></UiCard>

        <UiModal :show="open" :title="editing ? 'Editar etiqueta' : 'Nueva etiqueta'" size="sm" @close="open = false">
            <form id="tag-form" class="space-y-4" @submit.prevent="submit">
                <UiField label="Nombre" :error="form.errors.nombre">
                    <UiInput v-model="form.nombre" required maxlength="50" autofocus />
                </UiField>
                <UiField label="Color" :error="form.errors.color_hex">
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-for="c in colors"
                            :key="c"
                            type="button"
                            :class="['h-7 w-7 rounded-full ring-offset-2 ring-offset-surface', form.color_hex === c && 'ring-2 ring-fg']"
                            :style="{ backgroundColor: c }"
                            :aria-label="'Color ' + c"
                            @click="form.color_hex = c"
                        />
                        <input v-model="form.color_hex" type="color" class="h-7 w-10 cursor-pointer rounded border border-line bg-surface" aria-label="Otro color" />
                    </div>
                </UiField>
            </form>
            <template #footer>
                <UiButton @click="open = false">Cancelar</UiButton>
                <UiButton type="submit" form="tag-form" variant="primary" :loading="form.processing">{{ editing ? 'Guardar' : 'Crear' }}</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
