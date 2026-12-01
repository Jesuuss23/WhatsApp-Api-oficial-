<script setup>
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { Bot, CircleDollarSign, Coins, LifeBuoy, UserRound } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiCard, UiEmpty, UiStat, UiTabs } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    report: Object,
    periods: Array,
    spend: Object,
});

const usd = (n, d = 2) => (n === null || n === undefined ? '—' : 'US$ ' + Number(n).toFixed(d));
const period = ref(props.report.days);
const periodOptions = computed(() => props.periods.map((d) => ({ value: d, label: `${d} días` })));
function changePeriod(days) {
    period.value = days;
    router.get(route('reports.ai'), { days }, { preserveScroll: true, preserveState: true, only: ['report'] });
}

const funnels = computed(() => [
    { key: 'ia', title: 'Atendidas por la IA', icon: Bot, bar: 'bg-accent', rows: props.report.funnels.ia },
    { key: 'asesor', title: 'Atendidas por asesores', icon: UserRound, bar: 'bg-primary', rows: props.report.funnels.asesor },
]);
const iaConversion = computed(() => {
    const f = props.report.funnels.ia;
    return f[0].count ? Math.round((f[2].count / f[0].count) * 100) : null;
});

const weeks = computed(() => props.report.weekly);
const maxRate = computed(() => Math.max(10, ...weeks.value.map((w) => w.rate || 0)));
const hover = ref(null);
</script>

<template>
    <AuthenticatedLayout title="Rendimiento de la IA">
        <PageHeader title="Rendimiento de la IA" description="Hasta dónde llega cada conversación, por qué se deriva o se pierde y cuánto cuesta cada venta.">
            <UiTabs :model-value="period" :options="periodOptions" @update:model-value="changePeriod" />
        </PageHeader>

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <UiStat label="Conversión de la IA" :value="iaConversion !== null ? iaConversion + '%' : '—'" :hint="`${report.funnels.ia[2].count} pedidos de ${report.funnels.ia[0].count} chats`" :icon="Bot" tone="accent" />
            <UiStat label="Costo por venta de la IA" :value="usd(report.cost.per_sale, 3)" :hint="`${usd(report.cost.total)} en ${report.cost.sales} ventas (${money(report.cost.revenue, 0)})`" :icon="CircleDollarSign" tone="success" />
            <UiStat label="Costo por chat" :value="usd(report.cost.per_conversation, 4)" hint="Gasto de la IA entre chats atendidos" :icon="Coins" tone="info" />
            <UiStat label="Derivados a asesor" :value="report.handoff.total" :hint="`${report.handoff.rescued} terminaron en venta del equipo`" :icon="LifeBuoy" tone="warning" />
        </div>

        <!-- Embudos -->
        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            <UiCard v-for="f in funnels" :key="f.key" :title="f.title" :description="`Últimos ${report.days} días`">
                <template #actions><component :is="f.icon" class="h-4 w-4 text-fg-subtle" /></template>
                <ol class="space-y-3">
                    <li v-for="(row, i) in f.rows" :key="row.key">
                        <div class="mb-1 flex items-baseline justify-between text-sm">
                            <span class="font-medium text-fg">{{ row.label }}</span>
                            <span class="tabular-nums text-fg-muted">
                                <span class="font-semibold text-fg">{{ row.count }}</span>
                                <span class="ml-1 text-xs">{{ i ? row.percent + '%' : '' }}</span>
                            </span>
                        </div>
                        <div class="h-2.5 overflow-hidden rounded-full bg-subtle">
                            <div class="h-full rounded-full" :class="f.bar" :style="{ width: Math.max(row.count ? 2 : 0, row.percent) + '%' }" />
                        </div>
                    </li>
                </ol>
            </UiCard>
        </div>
        <p class="mt-2 text-xs text-fg-subtle">Cotización: se le envió un precio («S/ …») o ya tiene pedido. Pago: pedido aprobado para delivery, en ruta o entregado. Un chat puede aparecer en los dos embudos si la IA lo derivó.</p>

        <!-- Conversión semanal -->
        <UiCard class="mt-6" title="Conversión de la IA por semana" description="Chats atendidos por la IA que terminaron en pedido de la IA (sin cancelados). Semanas de lunes a domingo.">
            <div v-if="weeks.some((w) => w.handled)" class="relative flex h-48 gap-3">
                <div class="flex w-10 shrink-0 flex-col justify-between pb-6 text-right text-2xs tabular-nums text-fg-subtle" aria-hidden="true">
                    <span>{{ maxRate }}%</span><span>{{ Math.round(maxRate / 2) }}%</span><span>0%</span>
                </div>
                <div class="relative flex-1">
                    <div class="pointer-events-none absolute inset-x-0 top-0 bottom-6 flex flex-col justify-between" aria-hidden="true">
                        <div v-for="i in 3" :key="i" class="border-t border-line/70" />
                    </div>
                    <div class="absolute inset-0 flex items-end gap-[2px]" aria-hidden="true">
                        <div v-for="(w, i) in weeks" :key="w.week" class="relative flex h-full flex-1 flex-col items-center justify-end" @mouseenter="hover = i" @mouseleave="hover = null">
                            <div class="flex h-full w-full items-end justify-center pb-6">
                                <div :class="['w-full max-w-[2.5rem] rounded-t transition-colors', w.rate ? (hover === i ? 'bg-accent/80' : 'bg-accent') : 'bg-line']"
                                    :style="{ height: w.rate ? Math.max((w.rate / maxRate) * 100, 3) + '%' : '2px' }" />
                            </div>
                            <span :class="['absolute bottom-0 text-2xs', i === weeks.length - 1 ? 'font-semibold text-fg' : 'text-fg-subtle']">{{ i === weeks.length - 1 ? 'Esta sem.' : w.label }}</span>
                            <div v-if="hover === i" class="absolute bottom-10 z-10 whitespace-nowrap rounded-lg border border-line bg-surface px-2.5 py-1.5 text-xs shadow-pop">
                                <p class="font-semibold tabular-nums text-fg">{{ w.rate !== null ? w.rate + '%' : 'Sin chats' }}</p>
                                <p class="text-fg-subtle">{{ w.won }} de {{ w.handled }} chats · semana del {{ w.label }}</p>
                                <p class="text-fg-subtle">Gasto {{ usd(w.cost, 3) }}<span v-if="w.cost_per_sale !== null"> · {{ usd(w.cost_per_sale, 3) }} por venta</span></p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <UiEmpty v-else compact :icon="Bot" title="Todavía sin datos" description="Aparecerá cuando la IA atienda chats de clientes reales." />
            <table class="sr-only">
                <caption>Conversión semanal de la IA</caption>
                <thead><tr><th>Semana</th><th>Chats</th><th>Pedidos</th><th>Conversión</th><th>Gasto</th></tr></thead>
                <tbody><tr v-for="w in weeks" :key="w.week"><td>{{ w.week }}</td><td>{{ w.handled }}</td><td>{{ w.won }}</td><td>{{ w.rate }}%</td><td>{{ w.cost }}</td></tr></tbody>
            </table>
        </UiCard>

        <!-- Motivos -->
        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            <UiCard title="Por qué la IA derivó" :description="`${report.handoff_reasons.total} derivaciones · motivo elegido por la IA o por el sistema`">
                <ul v-if="report.handoff_reasons.items.length" class="space-y-3">
                    <li v-for="r in report.handoff_reasons.items" :key="r.key">
                        <div class="mb-1 flex justify-between text-sm"><span class="text-fg">{{ r.label }}</span><span class="tabular-nums text-fg-muted">{{ r.count }} · {{ r.percent }}%</span></div>
                        <div class="h-2 overflow-hidden rounded-full bg-subtle"><div class="h-full rounded-full bg-warning" :style="{ width: r.percent + '%' }" /></div>
                    </li>
                </ul>
                <UiEmpty v-else compact :icon="LifeBuoy" title="Sin derivaciones" description="La IA no pasó chats a asesores en este período." />
            </UiCard>

            <UiCard title="Por qué no se cerró la venta" :description="`${report.loss_reasons.total} chats de la IA sin pedido y sin actividad en 24 h`">
                <ul v-if="report.loss_reasons.items.length" class="space-y-3">
                    <li v-for="r in report.loss_reasons.items" :key="r.key">
                        <div class="mb-1 flex justify-between text-sm"><span class="text-fg">{{ r.label }}</span><span class="tabular-nums text-fg-muted">{{ r.count }} · {{ r.percent }}%</span></div>
                        <div class="h-2 overflow-hidden rounded-full bg-subtle"><div class="h-full rounded-full bg-danger" :style="{ width: r.percent + '%' }" /></div>
                    </li>
                </ul>
                <UiEmpty v-else compact :icon="Bot" title="Sin ventas perdidas" description="No hay chats de la IA sin pedido en este período." />
                <p class="mt-3 text-2xs text-fg-subtle">Se clasifica por la derivación, por lo que respondieron las herramientas (sin cobertura, agotado) y por lo que escribió el cliente (precio, molestia).</p>
            </UiCard>
        </div>

        <p class="mt-4 text-xs text-fg-subtle">
            Gasto del mes: {{ usd(spend.month) }}<span v-if="spend.budget"> de {{ usd(spend.budget, 0) }}</span>.
            <Link :href="route('ai-turns.index')" class="text-accent hover:underline">Ver el costo de cada respuesta</Link>
        </p>
    </AuthenticatedLayout>
</template>
