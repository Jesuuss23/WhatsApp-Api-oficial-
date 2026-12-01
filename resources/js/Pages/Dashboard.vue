<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { Bot, CircleDollarSign, Clock, Hourglass, MessageCircle, PackageCheck, ShoppingBag, Timer, Truck, Wallet } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAvatar, UiBadge, UiButton, UiCard, UiEmpty, UiStat } from '@/Components/ui';
import WeekSalesChart from '@/Components/Dashboard/WeekSalesChart.vue';
import AiSpendCard from '@/Components/Dashboard/AiSpendCard.vue';
import { money, relative, statusOf } from '@/lib/format';

const props = defineProps({
    greeting: String,
    chat: { type: Object, default: null },
    sales: { type: Object, default: null },
    delivery: { type: Object, default: null },
    waiting: { type: Array, default: () => [] },
    recentOrders: { type: Array, default: () => [] },
    aiSpend: { type: Object, default: null },
});

const page = usePage();
const firstName = computed(() => page.props.auth.user.nombre || page.props.auth.user.name);
const today = new Date().toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' });
const weekTotal = computed(() => props.sales?.week.reduce((s, d) => s + d.total, 0) ?? 0);
const responseLabel = computed(() => {
    const m = props.chat?.first_response_minutes;
    if (m === null || m === undefined) return '—';
    return m < 1 ? `${Math.round(m * 60)} s` : m < 60 ? `${m} min` : `${(m / 60).toFixed(1)} h`;
});
</script>

<template>
    <AuthenticatedLayout title="Inicio">
        <PageHeader :title="`${greeting}, ${firstName}`" :description="today.charAt(0).toUpperCase() + today.slice(1)">
            <UiButton v-if="chat" :href="route('chat.index')" variant="primary" :icon="MessageCircle">Abrir bandeja</UiButton>
        </PageHeader>

        <!-- Indicadores -->
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
            <template v-if="chat">
                <UiStat label="Conversaciones abiertas" :value="chat.open" :hint="`${chat.unread} sin leer · ${chat.with_ai} con la IA`" :icon="MessageCircle" />
                <UiStat label="Primera respuesta (hoy)" :value="responseLabel" hint="Promedio desde el primer mensaje" :icon="Timer" tone="info" />
            </template>
            <template v-if="sales">
                <UiStat label="Pedidos de hoy" :value="sales.orders_today" :hint="`${sales.ai_orders_today} registrados por la IA`" :icon="ShoppingBag" tone="accent" />
                <UiStat label="Ventas de hoy" :value="money(sales.revenue_today, 0)" hint="Sin cancelados ni rechazados" :icon="CircleDollarSign" tone="success" />
            </template>
            <UiStat
                v-if="chat"
                label="Conversión de la IA"
                :value="chat.ai_conversion ? chat.ai_conversion.rate + '%' : '—'"
                :hint="chat.ai_conversion ? `${chat.ai_conversion.won} de ${chat.ai_conversion.handled} chats terminaron en pedido` : 'Sin chats atendidos por la IA hoy'"
                :icon="Bot"
                tone="accent"
            />
            <UiStat
                v-if="sales"
                label="Pagos pendientes"
                :value="sales.pending_payments"
                :hint="`${money(sales.pending_amount, 0)} · ${sales.to_review} por validar`"
                :icon="Wallet"
                tone="warning"
            />
            <template v-if="delivery">
                <UiStat label="Mis entregas en ruta" :value="delivery.assigned" :icon="Truck" />
                <UiStat label="Entregados hoy" :value="delivery.delivered_today" :icon="PackageCheck" tone="success" />
                <UiStat label="Listos sin repartidor" :value="delivery.ready" :icon="Hourglass" tone="warning" />
            </template>
        </div>

        <div class="mt-6 grid gap-6 lg:grid-cols-5">
            <AiSpendCard v-if="aiSpend" :initial="aiSpend" class="lg:col-span-5" />

            <UiCard v-if="sales" class="lg:col-span-3" title="Ventas de los últimos 7 días" :description="`${money(weekTotal, 0)} en la semana`">
                <WeekSalesChart :days="sales.week" />
            </UiCard>

            <UiCard v-if="chat" :class="sales ? 'lg:col-span-2' : 'lg:col-span-5'" title="Esperando respuesta" description="Chats de asesor con mensajes sin leer, los más antiguos primero." flush>
                <ul v-if="waiting.length" class="divide-y divide-line">
                    <li v-for="w in waiting" :key="w.id">
                        <Link :href="route('chat.show', w.id)" class="flex items-center gap-3 px-5 py-3 hover:bg-subtle">
                            <UiAvatar :name="w.name" size="sm" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-medium text-fg">{{ w.name }}</span>
                                <span class="block truncate text-xs text-fg-subtle">{{ w.last }}</span>
                            </span>
                            <span class="flex shrink-0 flex-col items-end gap-1">
                                <span class="flex items-center gap-1 text-2xs text-warning"><Clock class="h-3 w-3" />{{ relative(w.since) }}</span>
                                <span class="rounded-full bg-primary px-1.5 text-2xs font-semibold text-primary-fg">{{ w.unread }}</span>
                            </span>
                        </Link>
                    </li>
                </ul>
                <UiEmpty v-else compact :icon="MessageCircle" title="Todo al día" description="No hay clientes esperando a un asesor." />
            </UiCard>

            <UiCard v-if="recentOrders.length" class="lg:col-span-5" title="Pedidos recientes" flush>
                <template #actions><UiButton :href="route('orders.index')" size="sm" variant="ghost">Ver todos</UiButton></template>
                <ul class="divide-y divide-line">
                    <li v-for="o in recentOrders" :key="o.id" class="flex items-center gap-3 px-5 py-3 text-sm">
                        <span class="w-14 font-medium text-fg-subtle">#{{ o.id }}</span>
                        <span class="min-w-0 flex-1 truncate font-medium text-fg">{{ o.client_name }}</span>
                        <UiBadge v-if="o.seller_type === 'ia'" tone="accent" size="xs">IA</UiBadge>
                        <UiBadge :tone="statusOf(o.status).tone" size="xs" class="hidden sm:inline-flex">{{ statusOf(o.status).label }}</UiBadge>
                        <span class="hidden w-24 text-right text-xs text-fg-subtle md:block">{{ relative(o.created_at) }}</span>
                        <span class="w-24 text-right font-semibold tabular-nums text-fg">{{ money(o.total) }}</span>
                    </li>
                </ul>
            </UiCard>

            <UiCard v-if="!chat && !sales && !delivery" class="lg:col-span-5">
                <UiEmpty title="Bienvenido" description="Usa el menú lateral para entrar a las secciones que tienes habilitadas." />
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
