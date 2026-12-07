<script setup>
import { computed, reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import { Banknote, CalendarClock, Camera, CheckCircle2, ChartNoAxesColumn, MapPinOff, Package, RotateCcw, Timer, Undo2 } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiButton, UiCard, UiEmpty, UiField, UiStat, UiTable } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    from: String,
    to: String,
    today: String,
    maxDays: Number,
    summary: Object,
    reasons: Array,
    couriers: Array,
});

const range = reactive({ from: props.from, to: props.to });

function apply() {
    router.get(route('delivery.metrics'), { from: range.from, to: range.to }, { preserveState: false });
}

function preset(days) {
    const end = new Date(props.today + 'T12:00:00');
    const start = new Date(end);
    start.setDate(start.getDate() - (days - 1));
    range.from = start.toISOString().slice(0, 10);
    range.to = props.today;
    apply();
}

const pct = (v) => (v === null || v === undefined ? '—' : `${v}%`);
const s = computed(() => props.summary);
const totalReasons = computed(() => props.reasons.reduce((n, r) => n + r.pending + r.returned, 0));
const hasData = computed(() => s.value.delivered + s.value.failed + s.value.returned > 0);
</script>

<template>
    <AuthenticatedLayout title="Métricas de delivery">
        <PageHeader title="Métricas de delivery" description="Puntualidad, entregas al primer intento, ubicaciones, fotos, efectivo y motivos de no entrega.">
            <UiButton :href="route('delivery.dispatch')" :icon="CalendarClock" size="sm">Despacho</UiButton>
            <UiButton :href="route('delivery.settlement')" :icon="Banknote" size="sm">Caja</UiButton>
        </PageHeader>

        <form class="mb-6 flex flex-wrap items-end gap-3" @submit.prevent="apply">
            <UiField label="Desde">
                <input v-model="range.from" type="date" class="ui-input w-auto" :max="today" required />
            </UiField>
            <UiField label="Hasta">
                <input v-model="range.to" type="date" class="ui-input w-auto" :max="today" required />
            </UiField>
            <UiButton type="submit" variant="primary" size="sm">Ver</UiButton>
            <div class="flex gap-1">
                <UiButton size="sm" variant="ghost" @click="preset(7)">7 días</UiButton>
                <UiButton size="sm" variant="ghost" @click="preset(30)">30 días</UiButton>
                <UiButton size="sm" variant="ghost" @click="preset(90)">90 días</UiButton>
            </div>
            <p class="w-full text-xs text-fg-subtle">Hasta {{ maxDays }} días por consulta. Fechas en hora de Lima.</p>
        </form>

        <UiEmpty v-if="!hasData" :icon="ChartNoAxesColumn" title="Sin entregas en estas fechas" description="Elige otro rango para ver las métricas." />

        <template v-else>
            <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <UiStat label="Entregas" :value="s.delivered" :icon="Package" :hint="`${s.failed} sin entregar · ${s.returned} devueltos`" />
                <UiStat label="A tiempo" :value="pct(s.on_time_rate)" :icon="Timer" tone="info" :hint="s.with_window ? `${s.on_time} de ${s.with_window} con franja` : 'Sin franjas en el rango'" />
                <UiStat label="Al primer intento" :value="pct(s.first_attempt_rate)" :icon="CheckCircle2" tone="success" :hint="`${s.first_attempt} de ${s.delivered}`" />
                <UiStat label="Sin ubicación exacta" :value="pct(s.imprecise_rate)" :icon="MapPinOff" :tone="s.imprecise ? 'warning' : 'success'" :hint="`${s.imprecise} entrega(s)`" />
                <UiStat label="Sin foto de entrega" :value="s.without_photo" :icon="Camera" :tone="s.without_photo ? 'warning' : 'success'" />
                <UiStat label="Efectivo esperado" :value="money(s.cash_expected)" :icon="Banknote" tone="accent" />
                <UiStat label="Faltante de efectivo" :value="money(s.cash_short)" :icon="Banknote" :tone="s.cash_short > 0 ? 'danger' : 'success'" :hint="`${s.cash_short_orders} pedido(s) con menos de lo esperado`" />
                <UiStat label="Devueltos a base" :value="s.returned" :icon="Undo2" :tone="s.returned ? 'warning' : 'success'" />
            </div>

            <div class="grid gap-6 lg:grid-cols-3">
                <UiCard class="lg:col-span-1" :padded="false">
                    <div class="border-b border-line p-4">
                        <h2 class="font-semibold text-fg">Motivos de no entrega</h2>
                        <p class="text-xs text-fg-subtle">Último intento fallido de cada pedido en el rango.</p>
                    </div>
                    <UiEmpty v-if="!reasons.length" :icon="CheckCircle2" title="Sin fallos" compact />
                    <ul v-else class="divide-y divide-line">
                        <li v-for="r in reasons" :key="r.key" class="p-4">
                            <div class="flex items-center justify-between gap-2 text-sm">
                                <span class="text-fg">{{ r.label }}</span>
                                <span class="font-semibold tabular-nums">{{ r.pending + r.returned }}</span>
                            </div>
                            <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-subtle" aria-hidden="true">
                                <div class="h-full rounded-full bg-warning" :style="{ width: `${((r.pending + r.returned) * 100) / totalReasons}%` }" />
                            </div>
                            <p class="mt-1 text-xs text-fg-subtle">
                                <RotateCcw class="inline h-3 w-3" aria-hidden="true" /> {{ r.pending }} por reprogramar · {{ r.returned }} devuelto(s)
                            </p>
                        </li>
                    </ul>
                </UiCard>

                <UiCard class="lg:col-span-2" :padded="false">
                    <div class="border-b border-line p-4">
                        <h2 class="font-semibold text-fg">Por repartidor</h2>
                    </div>
                    <UiTable min-width="720px">
                        <thead>
                            <tr>
                                <th>Repartidor</th>
                                <th class="text-right">Entregas</th>
                                <th class="text-right">A tiempo</th>
                                <th class="text-right">1er intento</th>
                                <th class="text-right">Sin entregar</th>
                                <th class="text-right">Sin foto</th>
                                <th class="text-right">Faltante</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in couriers" :key="c.id">
                                <td class="font-medium text-fg">{{ c.name }}</td>
                                <td class="text-right tabular-nums">{{ c.delivered }}</td>
                                <td class="text-right tabular-nums">{{ pct(c.on_time_rate) }}</td>
                                <td class="text-right tabular-nums">{{ pct(c.first_attempt_rate) }}</td>
                                <td class="text-right tabular-nums">{{ c.failed + c.returned }}</td>
                                <td class="text-right tabular-nums">{{ c.without_photo }}</td>
                                <td class="text-right tabular-nums" :class="c.cash_short > 0 ? 'text-danger' : ''">{{ money(c.cash_short) }}</td>
                            </tr>
                        </tbody>
                    </UiTable>
                </UiCard>
            </div>
        </template>
    </AuthenticatedLayout>
</template>
