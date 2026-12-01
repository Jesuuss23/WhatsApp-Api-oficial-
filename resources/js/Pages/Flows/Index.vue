<script setup>
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { Copy, History, Pause, Pencil, Play, Plus, Trash2, Workflow } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiTable } from '@/Components/ui';

defineProps({ flows: Array, legacyAutomations: Number });

const creating = ref(false);
const form = useForm({ name: '' });
const status = { active: ['Activo', 'success'], paused: ['Pausado', 'neutral'], draft: ['Borrador', 'warning'] };

const toggle = (f) => router.post(route('flows.toggle', f.id), {}, { preserveScroll: true });
const duplicate = (f) => router.post(route('flows.duplicate', f.id));
function destroy(f) {
    if (confirm(`¿Eliminar el flujo «${f.name}» y su historial? No se puede deshacer.`)) router.delete(route('flows.destroy', f.id), { preserveScroll: true });
}
const importLegacy = () => router.post(route('flows.import-automations'), {}, { preserveScroll: true });
</script>

<template>
    <AuthenticatedLayout title="Flujos">
        <PageHeader title="Flujos" description="Arma en un lienzo qué pasa cuando un cliente escribe, recibe una etiqueta, paga o deja de responder.">
            <UiButton :href="route('flows.runs.index')" :icon="History">Historial</UiButton>
            <UiButton variant="primary" :icon="Plus" @click="creating = true">Nuevo flujo</UiButton>
        </PageHeader>

        <UiAlert v-if="legacyAutomations" tone="warning" class="mb-4">
            Hay <b>{{ legacyAutomations }}</b> automatizaciones por pasos del sistema anterior. Conviértelas en flujos: se conserva en qué paso iba cada conversación.
            <template #actions><UiButton size="sm" @click="importLegacy">Convertir ahora</UiButton></template>
        </UiAlert>

        <UiCard flush>
            <UiTable v-if="flows.length" min-width="760px">
                <thead>
                    <tr><th>Flujo</th><th>Disparador</th><th>Estado</th><th>Últimos 7 días</th><th class="text-right">Acciones</th></tr>
                </thead>
                <tbody>
                    <tr v-for="f in flows" :key="f.id">
                        <td>
                            <Link :href="route('flows.edit', f.id)" class="font-medium text-fg hover:underline">{{ f.name }}</Link>
                            <p v-if="f.description" class="text-xs text-fg-muted">{{ f.description }}</p>
                            <p class="text-xs text-fg-subtle">Editado {{ f.updated_at }}</p>
                        </td>
                        <td class="text-fg-muted">{{ f.trigger || '—' }}</td>
                        <td>
                            <UiBadge :tone="status[f.status][1]" dot>{{ status[f.status][0] }}</UiBadge>
                            <p v-if="f.version" class="mt-1 text-xs text-fg-subtle">v{{ f.version }}<span v-if="f.unpublished" class="text-warning"> · cambios sin publicar</span></p>
                        </td>
                        <td>
                            <Link :href="route('flows.runs.index', { flow: f.id })" class="text-fg-muted hover:text-fg">
                                {{ f.week_runs }} ejecuciones<span v-if="f.week_failed" class="text-danger"> · {{ f.week_failed }} con error</span>
                            </Link>
                            <p v-if="f.active_runs" class="text-xs text-warning">{{ f.active_runs }} en curso</p>
                        </td>
                        <td>
                            <div class="flex justify-end gap-1">
                                <UiButton :href="route('flows.edit', f.id)" size="sm" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" title="Editar" />
                                <UiButton v-if="f.version" size="sm" variant="ghost" icon-only :icon="f.status === 'active' ? Pause : Play" :aria-label="f.status === 'active' ? 'Pausar' : 'Activar'" :title="f.status === 'active' ? 'Pausar' : 'Activar'" @click="toggle(f)" />
                                <UiButton size="sm" variant="ghost" icon-only :icon="Copy" aria-label="Duplicar" title="Duplicar" @click="duplicate(f)" />
                                <UiButton size="sm" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" title="Eliminar" @click="destroy(f)" />
                            </div>
                        </td>
                    </tr>
                </tbody>
            </UiTable>
            <UiEmpty v-else :icon="Workflow" title="Todavía no hay flujos" description="Crea el primero: por ejemplo, responder precios mayoristas cuando escriban “precio”.">
                <UiButton variant="primary" :icon="Plus" @click="creating = true">Nuevo flujo</UiButton>
            </UiEmpty>
        </UiCard>

        <UiModal :show="creating" title="Nuevo flujo" size="sm" @close="creating = false">
            <form id="flow-form" @submit.prevent="form.post(route('flows.store'))">
                <UiField label="Nombre" :error="form.errors.name">
                    <UiInput v-model="form.name" autofocus placeholder="Por ejemplo «Precios mayoristas»" />
                </UiField>
            </form>
            <template #footer>
                <UiButton @click="creating = false">Cancelar</UiButton>
                <UiButton type="submit" form="flow-form" variant="primary" :loading="form.processing">Crear y abrir el lienzo</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
