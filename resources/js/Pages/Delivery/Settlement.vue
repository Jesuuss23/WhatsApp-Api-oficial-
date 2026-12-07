<script setup>
import { computed, reactive, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Banknote, CheckCircle2, ChevronDown, ChevronLeft, ChevronRight, CloudOff, MapPin, Package, Scale, Wallet } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiStat } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    date: String,
    today: String,
    rows: Array,
    totals: Object,
    depot: Object,
});

// ---------------------------------------------------------------------
// Día
// ---------------------------------------------------------------------
function shift(days) {
    const d = new Date(props.date + 'T12:00:00');
    d.setDate(d.getDate() + days);
    go(d.toISOString().slice(0, 10));
}
function go(date) {
    if (!date || date > props.today) return;
    router.get(route('delivery.settlement'), { date }, { preserveState: false });
}
const dayLabel = computed(() =>
    new Date(props.date + 'T12:00:00').toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' }),
);
const isToday = computed(() => props.date === props.today);

// ---------------------------------------------------------------------
// Cierre por repartidor
// ---------------------------------------------------------------------
const open = reactive({});
const forms = reactive({});
function formFor(row) {
    if (!forms[row.repartidor_id]) {
        forms[row.repartidor_id] = useForm({
            repartidor_id: row.repartidor_id,
            date: props.date,
            handed_over: row.settlement?.handed_over ?? row.collected,
            note: row.settlement?.note ?? '',
        });
    }
    return forms[row.repartidor_id];
}
function close(row) {
    formFor(row).post(route('delivery.settlement.close'), { preserveScroll: true });
}
const diff = (row) => Math.round(((Number(formFor(row).handed_over) || 0) - row.expected) * 100) / 100;
const diffLabel = (d) => (Math.abs(d) < 0.01 ? 'Cuadra' : d > 0 ? `Sobran ${money(d)}` : `Faltan ${money(-d)}`);
const diffTone = (d) => (Math.abs(d) < 0.01 ? 'success' : 'danger');

// ---------------------------------------------------------------------
// Punto de partida
// ---------------------------------------------------------------------
const depotForm = useForm({ depot_address: props.depot.address ?? '' });
const editingDepot = ref(!props.depot.address);
function saveDepot() {
    depotForm.put(route('delivery.settings.update'), { preserveScroll: true, onSuccess: () => (editingDepot.value = !depotForm.depot_address) });
}
</script>

<template>
    <AuthenticatedLayout title="Caja del reparto">
        <PageHeader title="Caja del reparto" description="Efectivo que cada repartidor debía cobrar en el día, lo que marcó como cobrado y lo que entregó.">
            <UiButton :href="route('delivery.index')" :icon="Package" size="sm">Repartos</UiButton>
            <UiButton :href="route('delivery.schedules')" size="sm">Horarios</UiButton>
        </PageHeader>

        <!-- Selector de día -->
        <div class="mb-4 flex flex-wrap items-center gap-2">
            <UiButton size="sm" :icon="ChevronLeft" icon-only aria-label="Día anterior" @click="shift(-1)" />
            <input type="date" class="ui-input w-auto" :value="date" :max="today" @change="go($event.target.value)" />
            <UiButton size="sm" :icon="ChevronRight" icon-only aria-label="Día siguiente" :disabled="isToday" @click="shift(1)" />
            <UiButton v-if="!isToday" size="sm" variant="ghost" @click="go(today)">Hoy</UiButton>
            <span class="text-sm text-fg-subtle first-letter:uppercase">{{ dayLabel }}</span>
        </div>

        <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <UiStat label="Entregas" :value="totals.delivered" :icon="Package" />
            <UiStat label="Efectivo esperado" :value="money(totals.expected)" :icon="Banknote" tone="info" />
            <UiStat label="Marcado como cobrado" :value="money(totals.collected)" :icon="Wallet" tone="accent" />
            <UiStat label="Cajas abiertas" :value="totals.open" :icon="Scale" :tone="totals.open ? 'warning' : 'success'" :hint="totals.open ? 'Falta cerrar' : 'Todas cerradas'" />
        </div>

        <UiEmpty v-if="!rows.length" :icon="Wallet" title="Sin entregas este día" description="Cuando un repartidor confirme entregas, aparecerá aquí para cerrar su caja." />

        <div class="space-y-4">
            <UiCard v-for="row in rows" :key="row.repartidor_id" :padded="false">
                <div class="flex flex-wrap items-start justify-between gap-3 p-4">
                    <div>
                        <p class="font-semibold text-fg">{{ row.name }}</p>
                        <p class="text-sm text-fg-subtle">
                            {{ row.delivered }} entrega(s) · {{ row.cash_orders }} con cobro en efectivo
                        </p>
                    </div>
                    <UiBadge v-if="row.settlement" :tone="diffTone(row.settlement.difference)" :icon="CheckCircle2">
                        Cerrada · {{ diffLabel(row.settlement.difference) }}
                    </UiBadge>
                    <UiBadge v-else tone="warning">Caja abierta</UiBadge>
                </div>

                <dl class="grid grid-cols-3 gap-3 border-t border-line px-4 py-3 text-sm">
                    <div>
                        <dt class="text-xs text-fg-subtle">Debía cobrar</dt>
                        <dd class="font-semibold tabular-nums">{{ money(row.expected) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-fg-subtle">Marcó cobrado</dt>
                        <dd class="font-semibold tabular-nums">{{ money(row.collected) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-fg-subtle">Entregó</dt>
                        <dd class="font-semibold tabular-nums">{{ row.settlement ? money(row.settlement.handed_over) : '—' }}</dd>
                    </div>
                </dl>

                <UiAlert v-if="row.pending_cash >= 0.01" tone="warning" class="mx-4 mb-3">
                    En las entregas marcó {{ money(row.pending_cash) }} menos de lo que debía cobrar. Revisa las notas de cada pedido.
                </UiAlert>
                <UiAlert v-if="row.settlement?.after_close" tone="info" class="mx-4 mb-3">
                    Hubo {{ row.settlement.after_close }} entrega(s) después del cierre. Vuelve a cerrar para incluirlas.
                </UiAlert>
                <p v-if="row.settlement" class="px-4 pb-3 text-xs text-fg-subtle">
                    Cerró {{ row.settlement.closed_by }} el {{ row.settlement.closed_at }}<template v-if="row.settlement.note"> · «{{ row.settlement.note }}»</template>
                </p>

                <!-- Cerrar caja -->
                <form class="grid gap-3 border-t border-line bg-subtle/50 p-4 sm:grid-cols-[10rem_1fr_auto] sm:items-end" @submit.prevent="close(row)">
                    <UiField label="Efectivo entregado" :for="'handed-' + row.repartidor_id" :error="formFor(row).errors.handed_over">
                        <UiInput :id="'handed-' + row.repartidor_id" v-model="formFor(row).handed_over" type="number" inputmode="decimal" step="0.10" min="0" />
                    </UiField>
                    <UiField label="Nota" :for="'note-' + row.repartidor_id" :error="formFor(row).errors.note">
                        <UiInput :id="'note-' + row.repartidor_id" v-model="formFor(row).note" maxlength="500" placeholder="Opcional: vuelto pendiente, billete falso…" />
                    </UiField>
                    <div class="flex items-center gap-2">
                        <UiBadge :tone="diffTone(diff(row))">{{ diffLabel(diff(row)) }}</UiBadge>
                        <UiButton type="submit" variant="primary" :loading="formFor(row).processing">{{ row.settlement ? 'Volver a cerrar' : 'Cerrar caja' }}</UiButton>
                    </div>
                </form>

                <!-- Pedidos -->
                <button type="button" class="flex w-full items-center justify-between border-t border-line px-4 py-2.5 text-sm font-medium text-fg-muted hover:bg-subtle" @click="open[row.repartidor_id] = !open[row.repartidor_id]">
                    Ver pedidos ({{ row.orders.length }})
                    <ChevronDown :class="['h-4 w-4 transition-transform', open[row.repartidor_id] && 'rotate-180']" />
                </button>
                <ul v-if="open[row.repartidor_id]" class="divide-y divide-line border-t border-line text-sm">
                    <li v-for="o in row.orders" :key="o.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5">
                        <div class="min-w-0">
                            <p class="font-medium text-fg">#{{ o.id }} · {{ o.client_name }}</p>
                            <p class="text-xs text-fg-subtle">
                                {{ o.delivered_at }} · {{ o.district || 'sin distrito' }} · {{ o.payment || 'sin método de pago' }}
                                <span v-if="o.offline" class="ml-1 inline-flex items-center gap-1"><CloudOff class="h-3 w-3" /> subida al volver la señal</span>
                            </p>
                            <p v-if="o.note" class="text-xs text-fg-muted">«{{ o.note }}»</p>
                        </div>
                        <div class="text-right tabular-nums">
                            <p class="font-semibold">{{ money(o.total) }}</p>
                            <p v-if="o.on_delivery" :class="['text-xs', Math.abs((o.cash_collected ?? 0) - o.total) >= 0.01 ? 'text-danger' : 'text-success']">
                                cobró {{ money(o.cash_collected ?? 0) }}
                            </p>
                            <p v-else class="text-xs text-fg-subtle">ya pagado</p>
                        </div>
                    </li>
                </ul>
            </UiCard>
        </div>

        <!-- Punto de partida -->
        <UiCard title="Punto de partida de las rutas" description="Desde aquí se ordenan las paradas de cada repartidor." class="mt-6">
            <div v-if="!editingDepot && depot.address" class="flex flex-wrap items-center justify-between gap-2">
                <p class="flex items-center gap-2 text-sm">
                    <MapPin class="h-4 w-4 text-primary" />
                    <span class="break-all">{{ depot.address }}</span>
                    <span class="text-fg-subtle">({{ depot.lat }}, {{ depot.lng }})</span>
                </p>
                <UiButton size="sm" @click="editingDepot = true">Cambiar</UiButton>
            </div>
            <form v-else class="flex flex-col gap-2 sm:flex-row sm:items-start" @submit.prevent="saveDepot">
                <UiField class="flex-1" :error="depotForm.errors.depot_address" hint="Pega el enlace de Google Maps del local o escribe sus coordenadas: -12.0464, -77.0428. Déjalo vacío para no usar punto de partida.">
                    <UiInput v-model="depotForm.depot_address" maxlength="255" placeholder="https://www.google.com/maps/@-12.0464,-77.0428,17z" />
                </UiField>
                <UiButton type="submit" variant="primary" :loading="depotForm.processing">Guardar</UiButton>
            </form>
        </UiCard>
    </AuthenticatedLayout>
</template>
