<script setup>
import { reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { History, Search } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import RunDetail from '@/Components/Flows/RunDetail.vue';
import { PageHeader, UiBadge, UiCard, UiEmpty, UiInput, UiPagination, UiSelect, UiTable } from '@/Components/ui';

const props = defineProps({ runs: Object, filters: Object, flows: Array });

const f = reactive({ flow: props.filters.flow || null, status: props.filters.status || null, q: props.filters.q || '' });
const openRun = ref(null);
const statuses = {
    running: ['En curso', 'info'],
    waiting: ['Esperando', 'warning'],
    completed: ['Terminado', 'success'],
    failed: ['Falló', 'danger'],
    cancelled: ['Cancelado', 'neutral'],
};

let timer = null;
watch(
    () => ({ ...f }),
    (v, old) => {
        clearTimeout(timer);
        timer = setTimeout(
            () => router.get(route('flows.runs.index'), Object.fromEntries(Object.entries(v).filter(([, x]) => x)), { preserveState: true, preserveScroll: true, replace: true }),
            v.q !== old.q ? 350 : 0,
        );
    },
);
</script>

<template>
    <AuthenticatedLayout title="Historial de flujos">
        <PageHeader title="Historial de ejecuciones" description="Por qué pasos pasó cada conversación y dónde se detuvo." :back="route('flows.index')" />

        <UiCard flush>
            <div class="flex flex-wrap gap-2 border-b border-line p-4">
                <UiSelect v-model="f.flow" size="sm" class="w-auto" placeholder="Todos los flujos">
                    <option v-for="fl in flows" :key="fl.id" :value="fl.id">{{ fl.name }}</option>
                </UiSelect>
                <UiSelect v-model="f.status" size="sm" class="w-auto" placeholder="Todos los estados">
                    <option v-for="(l, k) in statuses" :key="k" :value="k">{{ l[0] }}</option>
                </UiSelect>
                <UiInput v-model="f.q" size="sm" :icon="Search" type="search" placeholder="Cliente o número" class="w-full sm:w-56" />
            </div>
            <UiTable v-if="runs.data.length" min-width="720px">
                <thead><tr><th>#</th><th>Inicio</th><th>Flujo</th><th>Cliente</th><th>Estado</th><th>Pasos</th></tr></thead>
                <tbody>
                    <tr v-for="r in runs.data" :key="r.id" class="cursor-pointer" @click="openRun = r.id">
                        <td class="text-fg-subtle">{{ r.id }}</td>
                        <td class="whitespace-nowrap text-fg-muted">{{ r.started_at }}</td>
                        <td>
                            <span class="font-medium">{{ r.flow.name }}</span>
                            <span v-if="r.version" class="text-fg-subtle"> · v{{ r.version }}</span>
                            <UiBadge v-if="r.is_test" tone="warning" size="xs" class="ml-1">prueba</UiBadge>
                        </td>
                        <td>{{ r.contact }}</td>
                        <td>
                            <UiBadge :tone="statuses[r.status][1]" dot>{{ statuses[r.status][0] }}</UiBadge>
                            <p v-if="r.error" class="mt-1 max-w-xs text-xs text-danger">{{ r.error }}</p>
                            <p v-else-if="r.status === 'waiting'" class="mt-1 text-xs text-fg-subtle">hasta {{ r.wait_until }}</p>
                        </td>
                        <td class="text-fg-muted">{{ r.steps_count }} · {{ r.messages_sent }} msj</td>
                    </tr>
                </tbody>
            </UiTable>
            <UiEmpty v-else :icon="History" title="Sin ejecuciones" />
            <div class="border-t border-line px-4"><UiPagination :links="runs.links" /></div>
        </UiCard>

        <RunDetail v-if="openRun" :run-id="openRun" @close="openRun = null" />
    </AuthenticatedLayout>
</template>
