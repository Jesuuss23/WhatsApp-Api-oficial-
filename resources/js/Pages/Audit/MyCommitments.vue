<script setup>
import { ref } from 'vue';
import axios from 'axios';
import { ListChecks } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiBadge, UiCard, UiCheckbox, UiEmpty } from '@/Components/ui';

/** Mis compromisos: lo que se acordó con el operador en las auditorías. */
const props = defineProps({
    commitments: { type: Array, default: () => [] },
    statuses: { type: Object, required: true },
});
const list = ref([...props.commitments]);

async function toggle(c, done) {
    const { data } = await axios.put(route('commitments.mine.update', c.id), { done });
    Object.assign(c, data);
}
</script>

<template>
    <AuthenticatedLayout title="Mis compromisos">
        <PageHeader title="Mis compromisos" description="Lo que acordaste en las auditorías con tu supervisor. Márcalos cuando los cumplas." />
        <UiCard :padded="false">
            <UiEmpty v-if="!list.length" :icon="ListChecks" title="No tienes compromisos" description="Aparecerán aquí después de una auditoría." />
            <ul v-else class="divide-y divide-line">
                <li v-for="c in list" :key="c.id" class="flex items-start justify-between gap-3 px-5 py-3">
                    <UiCheckbox :model-value="c.status === 'done'" :disabled="c.status === 'dropped'" :label="c.description"
                        :description="[c.audit, c.due_date ? `vence ${c.due_date}` : null].filter(Boolean).join(' · ')" @update:model-value="(v) => toggle(c, v)" />
                    <UiBadge v-if="c.overdue" tone="danger">Vencido</UiBadge>
                    <UiBadge v-else :tone="c.status === 'done' ? 'success' : c.status === 'dropped' ? 'neutral' : 'warning'">{{ statuses[c.status] }}</UiBadge>
                </li>
            </ul>
        </UiCard>
    </AuthenticatedLayout>
</template>
