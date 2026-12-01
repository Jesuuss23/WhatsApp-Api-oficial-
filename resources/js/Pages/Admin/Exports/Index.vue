<script setup>
import { reactive } from 'vue';
import { Download } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiButton, UiCard, UiCheckbox, UiField, UiInput, UiSelect } from '@/Components/ui';

defineProps({ tags: Array });

const form = reactive({ tag_ids: [], desde: '', hasta: '', estado_conversacion: null });

function download() {
    const params = new URLSearchParams();
    form.tag_ids.forEach((id) => params.append('tag_ids[]', id));
    if (form.desde) params.set('desde', form.desde);
    if (form.hasta) params.set('hasta', form.hasta);
    if (form.estado_conversacion) params.set('estado_conversacion', form.estado_conversacion);
    window.location.href = route('admin.exports.download') + '?' + params.toString();
}
</script>

<template>
    <AuthenticatedLayout title="Exportar datos">
        <div class="mx-auto max-w-2xl">
            <PageHeader title="Exportar clientes" description="Descarga un Excel con los clientes que cumplan los filtros. Cada descarga queda en el registro de auditoría." />
            <UiCard>
                <div class="space-y-5">
                    <UiField label="Etiquetas" hint="Sin marcar ninguna se exportan todos.">
                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                            <UiCheckbox v-for="t in tags" :key="t.id" v-model="form.tag_ids" :value="t.id" :label="t.nombre" />
                        </div>
                    </UiField>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <UiField label="Último mensaje desde"><UiInput v-model="form.desde" type="date" /></UiField>
                        <UiField label="Hasta"><UiInput v-model="form.hasta" type="date" /></UiField>
                    </div>
                    <UiField label="Estado de la conversación">
                        <UiSelect v-model="form.estado_conversacion" placeholder="Todos">
                            <option value="bot">Atiende la IA</option>
                            <option value="en_atencion">En atención</option>
                            <option value="pendiente">Pendiente</option>
                            <option value="cerrada">Cerrada</option>
                        </UiSelect>
                    </UiField>
                </div>
                <template #footer>
                    <UiButton variant="primary" :icon="Download" @click="download">Descargar Excel</UiButton>
                </template>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
