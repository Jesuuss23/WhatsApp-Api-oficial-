<script setup>
import axios from 'axios';
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Bike, Bot, Package, Trophy, UserRound, Wallet } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiModal, UiStat, UiTable } from '@/Components/ui';
import { money, number, statusOf } from '@/lib/format';

const props = defineProps({ metrics: Object });

const byType = computed(() => {
    const out = { ia: { total_amount: 0, total_orders: 0 }, humano: { total_amount: 0, total_orders: 0 } };
    (props.metrics.salesBySeller || []).forEach((s) => (out[s.seller_type === 'ia' ? 'ia' : 'humano'] = s));
    return out;
});
const iaShare = computed(() => {
    const total = Number(props.metrics.totalSales || 0);
    return total ? Math.round((Number(byType.value.ia.total_amount) / total) * 100) : 0;
});

// Un solo modal para el detalle de asesor o repartidor.
const detail = ref(null); // { kind, title, orders, loading }

async function open(kind, userId, name) {
    detail.value = { kind, title: name, orders: [], loading: true };
    const routeName = kind === 'seller' ? 'api.reports.ordersBySeller' : 'api.reports.ordersByRepartidor';
    try {
        const { data } = await axios.get(route(routeName, { user: userId }));
        detail.value.orders = data;
    } finally {
        detail.value.loading = false;
    }
}
</script>

<template>
    <AuthenticatedLayout title="Reportes">
        <PageHeader title="Reportes" description="Ventas entregadas por asesor y por la IA, y efectividad del reparto.">
            <UiButton :href="route('reports.ai')" :icon="Bot">Rendimiento de la IA</UiButton>
        </PageHeader>

        <div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <UiStat label="Ventas entregadas" :value="money(metrics.totalSales)" :hint="`${number(metrics.totalOrders)} pedidos completados`" :icon="Wallet" tone="success" />
            <UiStat label="Ventas de la IA" :value="money(byType.ia.total_amount)" :hint="`${number(byType.ia.total_orders)} pedidos · ${iaShare}% del total`" :icon="Bot" tone="accent" />
            <UiStat label="Ventas de asesores" :value="money(byType.humano.total_amount)" :hint="`${number(byType.humano.total_orders)} pedidos`" :icon="UserRound" tone="primary" />
            <UiStat label="Repartidores activos" :value="(metrics.deliveryPerformance || []).length" :icon="Bike" tone="info" />
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <UiCard title="Ranking de asesores" flush>
                <template #actions><Trophy class="h-4 w-4 text-warning" /></template>
                <UiEmpty v-if="!metrics.humanSales?.length" :icon="Trophy" title="Aún no hay ventas de asesores" compact />
                <UiTable v-else min-width="420px">
                    <thead>
                        <tr><th>Asesor</th><th class="text-right">Pedidos</th><th class="text-right">Vendido</th><th></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="(item, i) in metrics.humanSales" :key="item.user_id">
                            <td class="font-medium text-fg"><span class="mr-2 text-fg-subtle tabular-nums">{{ i + 1 }}.</span>{{ item.seller ? item.seller.name : 'Asesor' }}</td>
                            <td class="text-right tabular-nums">{{ item.total_orders }}</td>
                            <td class="text-right font-medium tabular-nums text-fg">{{ money(item.total_amount) }}</td>
                            <td class="text-right"><UiButton size="xs" variant="ghost" @click="open('seller', item.user_id, item.seller?.name || 'Asesor')">Ver pedidos</UiButton></td>
                        </tr>
                    </tbody>
                </UiTable>
            </UiCard>

            <UiCard title="Efectividad del reparto" flush>
                <UiEmpty v-if="!metrics.deliveryPerformance?.length" :icon="Bike" title="Aún no hay entregas" compact />
                <UiTable v-else min-width="480px">
                    <thead>
                        <tr><th>Repartidor</th><th class="text-right">Hoy</th><th class="text-right">Pendientes</th><th class="text-right">Total</th><th></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="rep in metrics.deliveryPerformance" :key="rep.repartidor_id">
                            <td class="font-medium text-fg">{{ rep.repartidor ? rep.repartidor.name : 'Repartidor' }}</td>
                            <td class="text-right tabular-nums">{{ rep.delivered_today || 0 }}</td>
                            <td class="text-right"><UiBadge :tone="rep.pending ? 'warning' : 'neutral'" size="xs">{{ rep.pending || 0 }}</UiBadge></td>
                            <td class="text-right font-medium tabular-nums text-fg">{{ rep.total_delivered }}</td>
                            <td class="text-right"><UiButton size="xs" variant="ghost" @click="open('repartidor', rep.repartidor_id, rep.repartidor?.name || 'Repartidor')">Ver detalle</UiButton></td>
                        </tr>
                    </tbody>
                </UiTable>
            </UiCard>
        </div>

        <UiModal :show="!!detail" :title="detail ? (detail.kind === 'seller' ? 'Pedidos de ' : 'Entregas de ') + detail.title : ''" size="lg" flush @close="detail = null">
            <template v-if="detail">
                <p v-if="detail.loading" class="p-6 text-center text-sm text-fg-subtle">Cargando…</p>
                <UiEmpty v-else-if="!detail.orders.length" :icon="Package" title="No hay pedidos registrados" compact />
                <UiTable v-else min-width="520px">
                    <thead>
                        <tr><th>Pedido</th><th>Cliente</th><th class="text-right">Total</th><th>{{ detail.kind === 'seller' ? 'Chat' : 'Estado' }}</th><th class="text-right">Fecha</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="order in detail.orders" :key="order.id">
                            <td class="tabular-nums">#{{ order.id }}</td>
                            <td class="text-fg">{{ order.client_name }}</td>
                            <td class="text-right tabular-nums">{{ money(order.total) }}</td>
                            <td v-if="detail.kind === 'seller'">
                                <Link v-if="order.conversation_id" :href="route('chat.show', order.conversation_id)" class="ui-link">Ir al chat</Link>
                                <span v-else class="text-fg-subtle">Sin chat</span>
                            </td>
                            <td v-else><UiBadge :tone="statusOf(order.status).tone" size="xs">{{ statusOf(order.status).label }}</UiBadge></td>
                            <td class="whitespace-nowrap text-right text-fg-subtle">{{ order.created_at }}</td>
                        </tr>
                    </tbody>
                </UiTable>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
