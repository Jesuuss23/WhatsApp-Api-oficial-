<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { ClipboardList, Plus } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiEmpty, UiField, UiInput, UiModal, UiPagination } from '@/Components/ui';
import { dateShort } from '@/lib/format';

/** Reportes → Sesiones de auditoría: lista y creación. */
const props = defineProps({
    audits: { type: Object, required: true },
    operators: { type: Array, default: () => [] },
    defaults: { type: Object, required: true },
    overdue: { type: Number, default: 0 },
});

const showNew = ref(false);
const form = useForm({
    title: props.defaults.title,
    period_from: props.defaults.from,
    period_to: props.defaults.to,
    participants: props.operators.map((o) => o.id),
});

function toggle(id, on) {
    form.participants = on ? [...new Set([...form.participants, id])] : form.participants.filter((p) => p !== id);
}

function create() {
    form.post(route('audits.store'));
}

const statusLabel = { open: 'En curso', closing: 'Generando acta', closed: 'Cerrada' };
const statusTone = { open: 'info', closing: 'warning', closed: 'success' };
</script>

<template>
    <AuthenticatedLayout title="Sesiones de auditoría">
        <PageHeader title="Sesiones de auditoría" description="Reuniones de revisión con tu equipo: métricas, preguntas al asistente y, al cerrar, un acta con compromisos por operador.">
            <UiButton variant="primary" :icon="Plus" @click="showNew = true">Nueva auditoría</UiButton>
        </PageHeader>

        <UiAlert v-if="overdue" tone="warning" class="mb-4">Hay {{ overdue }} compromiso(s) vencido(s) sin cumplir. Revísalos en la próxima auditoría.</UiAlert>

        <UiCard :padded="false">
            <UiEmpty v-if="!audits.data.length" :icon="ClipboardList" title="Todavía no hay auditorías"
                description="Crea la primera: elige el periodo y a los operadores que vas a revisar." />
            <ul v-else class="divide-y divide-line">
                <li v-for="a in audits.data" :key="a.id">
                    <Link :href="route('audits.show', a.id)" class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 hover:bg-subtle">
                        <span class="min-w-0">
                            <span class="block font-medium text-fg">{{ a.title }}</span>
                            <span class="block text-xs text-fg-subtle">{{ a.period_from }} al {{ a.period_to }} · {{ a.participants.join(', ') }} · por {{ a.creator || '—' }}, {{ dateShort(a.created_at) }}</span>
                        </span>
                        <span class="flex items-center gap-2">
                            <UiBadge v-if="a.commitments" tone="neutral">{{ a.pending }} de {{ a.commitments }} compromisos pendientes</UiBadge>
                            <UiBadge :tone="statusTone[a.status]">{{ statusLabel[a.status] }}</UiBadge>
                        </span>
                    </Link>
                </li>
            </ul>
        </UiCard>
        <UiPagination :links="audits.links" />

        <UiModal v-if="showNew" title="Nueva auditoría" @close="showNew = false">
            <form class="space-y-4" @submit.prevent="create">
                <UiField label="Título" :error="form.errors.title"><UiInput v-model="form.title" /></UiField>
                <div class="grid grid-cols-2 gap-3">
                    <UiField label="Desde" :error="form.errors.period_from"><UiInput v-model="form.period_from" type="date" /></UiField>
                    <UiField label="Hasta" :error="form.errors.period_to"><UiInput v-model="form.period_to" type="date" /></UiField>
                </div>
                <UiField label="Operadores a revisar" :error="form.errors.participants">
                    <p v-if="!operators.length" class="text-sm text-fg-subtle">Todavía no hay operadores con métricas. Se calculan cada noche en Resúmenes diarios.</p>
                    <div v-else class="grid max-h-56 gap-2 overflow-y-auto sm:grid-cols-2">
                        <UiCheckbox v-for="o in operators" :key="o.id" :model-value="form.participants.includes(o.id)" :label="o.name" @update:model-value="(v) => toggle(o.id, v)" />
                    </div>
                </UiField>
                <div class="flex justify-end gap-2">
                    <UiButton variant="ghost" @click="showNew = false">Cancelar</UiButton>
                    <UiButton type="submit" variant="primary" :loading="form.processing" :disabled="!form.participants.length">Empezar</UiButton>
                </div>
            </form>
        </UiModal>
    </AuthenticatedLayout>
</template>
