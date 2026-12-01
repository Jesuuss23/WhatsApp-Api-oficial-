<script setup>
import { reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { ClipboardList, MessageCircle, Search } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiInput, UiPagination, UiSelect, UiTable, UiTabs } from '@/Components/ui';
import { dateTime, money, statusOf } from '@/lib/format';

const props = defineProps({
    orders: Object,
    filters: Object,
    statuses: Array,
});

const f = reactive({ ...props.filters });
const statusTabs = [
    { value: null, label: 'Todos' },
    ...props.statuses.filter((s) => s.count || ['pendiente_pago', 'pago_revision', 'en_ruta', 'entregado'].includes(s.value)).map((s) => ({ value: s.value, label: s.label, count: s.count })),
];
const expanded = ref(null);

let timer = null;
watch(
    () => ({ ...f }),
    (v, old) => {
        clearTimeout(timer);
        timer = setTimeout(
            () => router.get(route('orders.index'), clean(v), { preserveState: true, preserveScroll: true, replace: true }),
            v.search !== old?.search ? 350 : 0,
        );
    },
);
const clean = (o) => Object.fromEntries(Object.entries(o).filter(([, v]) => v && v !== 'all'));
</script>

<template>
    <AuthenticatedLayout title="Pedidos">
        <PageHeader title="Pedidos" description="Todos los pedidos registrados por la IA y por el equipo." />

        <UiCard flush>
            <div class="flex flex-col gap-3 border-b border-line p-4 lg:flex-row lg:items-center">
                <UiTabs v-model="f.status" :options="statusTabs" size="sm" class="max-w-full" />
                <div class="flex flex-1 flex-wrap gap-2 lg:justify-end">
                    <UiInput v-model="f.search" :icon="Search" size="sm" type="search" placeholder="Cliente, teléfono, distrito o #" class="w-full sm:w-64" />
                    <UiSelect v-model="f.period" size="sm" class="w-auto" aria-label="Periodo">
                        <option value="all">Todo</option>
                        <option value="today">Hoy</option>
                        <option value="week">Esta semana</option>
                        <option value="month">Este mes</option>
                    </UiSelect>
                    <UiSelect v-model="f.seller" size="sm" class="w-auto" aria-label="Vendido por">
                        <option :value="null">IA y asesores</option>
                        <option value="ia">Vendido por la IA</option>
                        <option value="humano">Vendido por asesor</option>
                    </UiSelect>
                </div>
            </div>

            <UiTable v-if="orders.data.length" min-width="860px">
                <thead>
                    <tr>
                        <th>Pedido</th>
                        <th>Cliente</th>
                        <th>Entrega</th>
                        <th>Estado</th>
                        <th>Vendido por</th>
                        <th class="text-right">Total</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="o in orders.data" :key="o.id">
                        <tr class="cursor-pointer" @click="expanded = expanded === o.id ? null : o.id">
                            <td>
                                <p class="font-medium text-fg">#{{ o.id }}</p>
                                <p class="text-xs text-fg-subtle">{{ dateTime(o.created_at) }}</p>
                            </td>
                            <td>
                                <p class="font-medium text-fg">{{ o.client_name }}</p>
                                <p class="font-mono text-xs text-fg-subtle">{{ o.phone }}</p>
                            </td>
                            <td>
                                <p class="text-fg">{{ o.district }}</p>
                                <p class="text-xs text-fg-subtle">{{ o.repartidor ? 'Repartidor: ' + o.repartidor : 'Sin repartidor' }}</p>
                            </td>
                            <td>
                                <UiBadge :tone="statusOf(o.status).tone" dot>{{ o.status_label }}</UiBadge>
                                <p v-if="o.sync || o.fulfillment" :class="['mt-1 text-2xs', o.sync === 'failed' ? 'text-danger' : o.sync === 'pending' ? 'text-warning' : 'text-fg-subtle']">
                                    {{ o.sync === 'failed' ? 'No llegó a tu sistema' : o.sync === 'pending' ? 'Reintentando envío' : o.fulfillment || 'En tu sistema' }}<span v-if="o.external_ref" class="font-mono"> · {{ o.external_ref }}</span>
                                </p>
                            </td>
                            <td>
                                <UiBadge :tone="o.seller_type === 'ia' ? 'accent' : 'neutral'" size="xs">{{ o.seller_type === 'ia' ? 'IA' : o.seller || 'Asesor' }}</UiBadge>
                            </td>
                            <td class="text-right font-semibold tabular-nums">{{ money(o.total) }}</td>
                            <td class="text-right" @click.stop>
                                <UiButton v-if="o.conversation_id" :href="route('chat.show', o.conversation_id)" size="xs" variant="ghost" :icon="MessageCircle">Chat</UiButton>
                            </td>
                        </tr>
                        <tr v-if="expanded === o.id" class="hover:bg-transparent">
                            <td colspan="7" class="bg-subtle/40">
                                <div class="grid gap-4 py-1 text-sm sm:grid-cols-3">
                                    <div class="sm:col-span-2">
                                        <p class="mb-1 text-2xs font-semibold uppercase tracking-wide text-fg-subtle">Detalle</p>
                                        <p class="whitespace-pre-line text-fg">{{ o.details }}</p>
                                    </div>
                                    <div class="space-y-1">
                                        <p class="text-2xs font-semibold uppercase tracking-wide text-fg-subtle">Dirección</p>
                                        <p class="text-fg">{{ o.address }}</p>
                                        <p class="text-xs text-fg-subtle">Pago: {{ o.payment_method || 'sin definir' }}{{ o.paid_at ? ' · pagado ' + dateTime(o.paid_at) : '' }}</p>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </UiTable>
            <UiEmpty v-else :icon="ClipboardList" title="No hay pedidos con estos filtros" description="Cambia el estado, el periodo o la búsqueda." />

            <div class="border-t border-line px-4">
                <UiPagination :links="orders.links" :meta="`${orders.total ?? orders.data.length} pedidos`" />
            </div>
        </UiCard>
    </AuthenticatedLayout>
</template>
