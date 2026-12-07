<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import axios from 'axios';
import { router, useForm } from '@inertiajs/vue3';
import {
    CalendarClock, CircleSlash, ExternalLink, Flag, MapPin, Package, Play, Plus, RotateCcw, Search, Trash2, Truck, X,
    ChartNoAxesColumn, Printer,
} from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiEmpty, UiField, UiInput, UiModal } from '@/Components/ui';
import DeliveryMap from '@/Components/Map/DeliveryMap.vue';
import PinOrderModal from '@/Components/Map/PinOrderModal.vue';

const props = defineProps({
    date: { type: String, required: true },
    today: { type: String, required: true },
    closure: { type: String, default: null },
    isClosed: { type: Boolean, default: false },
    departures: { type: Array, default: () => [] },
    runs: { type: Array, default: () => [] },
    couriers: { type: Array, default: () => [] },
    availableOrders: { type: Array, default: () => [] },
    trackingRuns: { type: Array, default: () => [] },
    failedOrders: { type: Array, default: () => [] },
    depot: { type: Object, default: null },
});

// ---- Mapa y pines ----
const RUN_COLORS = ['#2563eb', '#db2777', '#ea580c', '#7c3aed', '#0d9488', '#ca8a04'];
const pinning = ref(null);
const needsPin = (order) => !order.location || order.location.approximate;
function onPinned() {
    router.reload({ only: ['runs', 'availableOrders', 'trackingRuns'], preserveScroll: true });
}
// Paradas de las salidas planificadas (color por salida) y pedidos sin programar (gris).
const planStops = computed(() => [
    ...props.runs.filter((run) => run.status === 'planned').flatMap((run, r) =>
        run.orders.filter((o) => o.location).map((o, i) => ({
            id: o.id, lat: o.location.lat, lng: o.location.lng, number: i + 1, color: RUN_COLORS[r % RUN_COLORS.length],
            label: `#${o.id} · ${o.client_name}`, detail: `${run.name} · ${o.district}`, approximate: o.location.approximate,
        })),
    ),
    ...props.availableOrders.filter((o) => o.location).map((o) => ({
        id: o.id, lat: o.location.lat, lng: o.location.lng, number: '', color: '#64748b',
        label: `#${o.id} · ${o.client_name}`, detail: `Sin programar · ${o.district}`, approximate: o.location.approximate,
    })),
]);
const plannedRuns = computed(() => props.runs.filter((run) => run.status === 'planned'));
const imprecise = computed(() => [
    ...props.availableOrders.filter(needsPin),
    ...plannedRuns.value.flatMap((run) => run.orders.filter(needsPin)),
]);
const trackingStops = computed(() => (selectedTrackingRun.value?.orders ?? []).filter((o) => o.location).map((o, i) => ({
    id: o.id, lat: o.location.lat, lng: o.location.lng, number: i + 1,
    label: `#${o.id} · ${o.client_name}`, detail: o.district, approximate: o.location.approximate,
    done: o.status === 'entregado' || !!o.arrived_at,
})));
const trackingCourier = computed(() => {
    const run = selectedTrackingRun.value;
    return run?.last_lat != null ? { lat: run.last_lat, lng: run.last_lng, label: `${run.courier || 'Repartidor'} · ${formatTime(run.last_location_at) ?? ''}` } : null;
});

const selectedDate = ref(props.date);
const search = ref('');
const selectedOrder = ref(null);
const showAssign = ref(false);
const orderForm = useForm({
    run_id: null,
    delivery_window_start: '',
    delivery_window_end: '',
});

watch(() => props.date, (value) => { selectedDate.value = value; });
watch(selectedDate, (value) => {
    if (value && value !== props.date) {
        router.get(route('delivery.dispatch'), { date: value }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }
});

const liveRuns = ref(props.trackingRuns ?? []);
const selectedTrackingRunId = ref(null);
const newArrivalAlerts = ref([]);
const announcedArrivalIds = new Set();
let livePollTimer = null;
let arrivalAlertTimer = null;
let livePollInitialized = false;

const selectedTrackingRun = computed(() =>
    liveRuns.value.find((run) => run.id === selectedTrackingRunId.value) ?? liveRuns.value[0] ?? null,
);

function formatTime(value) {
    return value
        ? new Date(value).toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' })
        : null;
}

async function refreshLiveRuns() {
    try {
        const response = await axios.get(route('delivery.dispatch.live'), {
            params: { date: props.date },
            headers: { Accept: 'application/json' },
            timeout: 15000,
        });
        const nextRuns = response.data.runs ?? [];
        const arrivals = [];
        for (const run of nextRuns) {
            for (const order of run.orders ?? []) {
                if (!order.arrived_at) continue;
                const key = String(order.id);
                if (livePollInitialized && !announcedArrivalIds.has(key)) {
                    arrivals.push({ key, orderId: order.id, clientName: order.client_name, runName: run.name });
                }
                announcedArrivalIds.add(key);
            }
        }
        liveRuns.value = nextRuns;
        livePollInitialized = true;
        if (arrivals.length) {
            newArrivalAlerts.value = arrivals;
            if (arrivalAlertTimer) window.clearTimeout(arrivalAlertTimer);
            arrivalAlertTimer = window.setTimeout(() => { newArrivalAlerts.value = []; }, 10000);
        }
    } catch {
        // Se conserva la última ubicación visible y se vuelve a consultar en el siguiente ciclo.
    }
}

watch(() => props.trackingRuns, (runs) => { liveRuns.value = runs ?? []; }, { deep: true });
watch(() => props.date, () => {
    announcedArrivalIds.clear();
    livePollInitialized = false;
    newArrivalAlerts.value = [];
    refreshLiveRuns();
});

onMounted(() => {
    refreshLiveRuns();
    livePollTimer = window.setInterval(refreshLiveRuns, 20000);
});

onBeforeUnmount(() => {
    if (livePollTimer) window.clearInterval(livePollTimer);
    if (arrivalAlertTimer) window.clearTimeout(arrivalAlertTimer);
});

const filteredOrders = computed(() => {
    const term = search.value.trim().toLowerCase();
    if (!term) return props.availableOrders;
    return props.availableOrders.filter((order) =>
        [order.client_name, order.phone, order.district, order.address, order.details, String(order.id)]
            .filter(Boolean)
            .join(' ')
            .toLowerCase()
            .includes(term),
    );
});

function canAddOrder(run) {
    return run.status === 'planned'
        && run.accepts_orders
        && (!run.max_stops || run.order_count < run.max_stops);
}

function openAssign(order) {
    selectedOrder.value = order;
    orderForm.reset();
    orderForm.clearErrors();
    orderForm.run_id = props.runs.find(canAddOrder)?.id ?? null;
    showAssign.value = true;
}

function assignOrder() {
    if (!selectedOrder.value || !orderForm.run_id) return;
    orderForm.post(route('delivery.dispatch.runs.orders.store', {
        run: orderForm.run_id,
        order: selectedOrder.value.id,
    }), {
        preserveScroll: true,
        onSuccess: () => {
            showAssign.value = false;
            selectedOrder.value = null;
            orderForm.reset();
        },
    });
}

function createRun(departure) {
    router.post(route('delivery.dispatch.runs.store'), {
        date: props.date,
        source_type: departure.source_type,
        source_id: departure.source_id,
    }, { preserveScroll: true });
}

function changeCourier(run, event) {
    router.put(route('delivery.dispatch.runs.courier', { run: run.id }), {
        repartidor_id: event.target.value || null,
    }, { preserveScroll: true });
}

function removeOrder(run, order) {
    if (!confirm('¿Retirar el pedido #' + order.id + ' de esta salida?')) return;
    router.delete(route('delivery.dispatch.runs.orders.destroy', {
        run: run.id,
        order: order.id,
    }), { preserveScroll: true });
}

// Iniciar = confirmar qué pedidos se cargaron. Lo que no subió vuelve a «Pedidos disponibles».
const loading = ref(null);
const loadedIds = ref([]);
const startForm = useForm({ loaded_order_ids: [] });

function startRun(run) {
    loading.value = run;
    loadedIds.value = run.orders.map((order) => order.id);
}

function confirmStart() {
    startForm.loaded_order_ids = loadedIds.value;
    startForm.post(route('delivery.runs.start', { run: loading.value.id }), {
        preserveScroll: true,
        onSuccess: () => (loading.value = null),
    });
}

function finishRun(run) {
    if (!confirm('¿Terminar la salida ' + run.name + '? Los pedidos que sigan en ruta quedarán como «No entregado» para reprogramarlos.')) return;
    router.post(route('delivery.runs.finish', { run: run.id }), {}, { preserveScroll: true });
}

function rescheduleOrder(order) {
    router.post(route('delivery.dispatch.orders.reschedule', { order: order.id }), {}, { preserveScroll: true });
}

function cancelFailedOrder(order) {
    const note = prompt('¿Por qué se cancela el pedido #' + order.id + '? (queda registrado)');
    if (!note || !note.trim()) return;
    router.post(route('delivery.dispatch.orders.cancel', { order: order.id }), { note: note.trim() }, { preserveScroll: true });
}

function orderBadge(order) {
    if (order.status === 'entregado') return { tone: 'success', text: 'Entregado' };
    if (order.status === 'no_entregado') return { tone: 'danger', text: 'No entregado' + (order.failure_reason ? ': ' + order.failure_reason : '') };
    if (order.status === 'cancelado') return { tone: 'neutral', text: 'Cancelado' };
    return { tone: 'info', text: 'En ruta' };
}

function statusLabel(status) {
    return ({
        planned: 'Programada',
        in_route: 'En ruta',
        completed: 'Completada',
        cancelled: 'Cancelada',
    })[status] ?? status;
}

function statusTone(status) {
    return status === 'completed' ? 'success' : status === 'in_route' ? 'info' : status === 'cancelled' ? 'danger' : 'warning';
}

function startHint(run) {
    if (run.courier_busy) return 'El repartidor tiene otra salida en curso.';
    if (!run.repartidor_id) return 'Asigna un repartidor para iniciar.';
    if (!run.order_count) return 'Agrega al menos un pedido.';
    if (props.date !== props.today) return 'La salida se inicia el día programado.';
    return 'Disponible desde las ' + run.departure_time + '.';
}
</script>

<template>
    <AuthenticatedLayout title="Despacho diario">
        <PageHeader title="Despacho diario" description="Programa pedidos aprobados en una salida, asigna al repartidor e inicia la ruta cuando llegue la hora.">
            <UiButton :href="route('delivery.schedules')" :icon="CalendarClock" size="sm">Horarios</UiButton>
            <UiButton :href="route('delivery.index')" :icon="Truck" size="sm">Repartos activos</UiButton>
            <UiButton :href="route('delivery.metrics')" :icon="ChartNoAxesColumn" size="sm">Métricas</UiButton>
        </PageHeader>

        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <UiField label="Fecha del despacho">
                <UiInput v-model="selectedDate" type="date" />
            </UiField>
            <p class="text-sm text-fg-muted">Las salidas futuras quedan programadas; el repartidor las recibe al iniciar el recorrido.</p>
        </div>

        <UiAlert v-if="isClosed" tone="warning" class="mb-4">
            Este día está marcado como cerrado<span v-if="closure">: {{ closure }}</span>. Las salidas adicionales autorizadas siguen disponibles abajo.
        </UiAlert>

        <UiAlert v-if="newArrivalAlerts.length" tone="success" class="mb-4">
            <p v-for="arrival in newArrivalAlerts" :key="arrival.key">
                Llegó a la parada #{{ arrival.orderId }} · {{ arrival.clientName }} ({{ arrival.runName }}).
            </p>
        </UiAlert>

        <UiCard v-if="liveRuns.length" title="Seguimiento en vivo" :padded="false" class="mb-4">
            <UiAlert
                v-if="liveRuns.some((run) => run.orders.some((order) => !order.arrived_at && (order.eta_overdue || order.window_risk)))"
                tone="danger"
                class="mx-3 mt-3"
            >
                Hay paradas con más de 10 minutos de retraso estimado o con una ETA fuera de la ventana acordada.
            </UiAlert>
            <div class="grid gap-4 p-3 lg:grid-cols-[minmax(0,1.4fr)_minmax(18rem,1fr)]">
                <div class="min-w-0">
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <label class="flex items-center gap-2 text-sm font-medium text-fg">
                            <MapPin class="h-4 w-4 text-primary" />
                            Salida
                            <select v-model.number="selectedTrackingRunId" class="ui-input">
                                <option v-for="run in liveRuns" :key="run.id" :value="run.id">{{ run.name }} · {{ run.courier || 'Sin repartidor' }}</option>
                            </select>
                        </label>
                        <UiBadge v-if="selectedTrackingRun?.stale" tone="warning">Ubicación antigua</UiBadge>
                        <UiBadge v-else-if="selectedTrackingRun?.last_lat" tone="success">En vivo</UiBadge>
                    </div>
                    <DeliveryMap :key="selectedTrackingRun?.id" :stops="trackingStops" :courier="trackingCourier" :depot="depot" height="16rem" />
                    <p v-if="!trackingCourier" class="mt-1 text-xs text-fg-muted">El repartidor aún no ha compartido su ubicación.</p>
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-fg-muted">
                        <span v-if="selectedTrackingRun?.last_location_at">
                            Última actualización: {{ formatTime(selectedTrackingRun.last_location_at) }}
                            <span v-if="selectedTrackingRun.last_accuracy">· precisión ±{{ Math.round(selectedTrackingRun.last_accuracy) }} m</span>
                        </span>
                        <span v-else>Esperando el primer punto de ubicación.</span>
                        <a
                            v-if="selectedTrackingRun?.maps_url"
                            :href="selectedTrackingRun.maps_url"
                            target="_blank"
                            rel="noopener"
                            class="inline-flex items-center gap-1 font-medium text-accent hover:underline"
                        >
                            Abrir mapa <ExternalLink class="h-3.5 w-3.5" />
                        </a>
                    </div>
                </div>
                <div v-if="selectedTrackingRun" class="min-w-0">
                    <p class="mb-2 text-sm font-semibold text-fg">Paradas de {{ selectedTrackingRun.name }}</p>
                    <div class="max-h-80 divide-y divide-line overflow-y-auto rounded-lg border border-line">
                        <div v-for="order in selectedTrackingRun.orders" :key="order.id" class="flex items-start justify-between gap-3 p-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-fg">#{{ order.id }} · {{ order.client_name }}</p>
                                <p class="text-xs text-fg-muted">{{ order.district }}</p>
                                <p v-if="order.arrived_at" class="mt-1 text-xs text-success">Llegó {{ formatTime(order.arrived_at) }}</p>
                                <p v-else-if="order.estimated_at" :class="['mt-1 text-xs', order.eta_overdue || order.window_risk ? 'text-danger' : 'text-fg-muted']">
                                    ETA aprox. {{ formatTime(order.estimated_at) }}
                                    <span v-if="order.window_start && order.window_end"> · ventana {{ order.window_start }}–{{ order.window_end }}</span>
                                    <span v-if="order.location_approximate"> · ubicación por distrito</span>
                                </p>
                                <p v-else-if="!order.arrived_at" class="mt-1 text-xs text-fg-subtle">Sin ETA: falta una ubicación o el punto de partida.</p>
                            </div>
                            <UiBadge
                                :tone="order.status === 'entregado' ? 'success' : order.arrived_at ? 'info' : order.eta_overdue || order.window_risk ? 'danger' : 'neutral'"
                                size="xs"
                            >
                                {{ order.status === 'entregado' ? 'Entregado' : order.arrived_at ? 'En la parada' : order.eta_overdue ? 'Retraso >10 min' : order.window_risk ? 'Fuera de ventana' : 'Pendiente' }}
                            </UiBadge>
                        </div>
                    </div>
                </div>
            </div>
        </UiCard>

        <UiCard v-if="planStops.length || imprecise.length" title="Mapa del despacho" :padded="false" class="mb-4">
            <div class="grid gap-4 p-3 lg:grid-cols-[minmax(0,1.6fr)_minmax(16rem,1fr)]">
                <div class="min-w-0">
                    <DeliveryMap :stops="planStops" :depot="depot" :route="false" height="18rem" />
                    <p class="mt-2 flex flex-wrap gap-3 text-xs text-fg-muted">
                        <span v-for="(run, r) in plannedRuns" :key="run.id" class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full" :style="{ background: RUN_COLORS[r % RUN_COLORS.length] }" />{{ run.name }}</span>
                        <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full bg-slate-500" />Sin programar</span>
                        <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full border-2 border-dashed border-amber-500" />Ubicación aproximada</span>
                    </p>
                </div>
                <div class="min-w-0">
                    <UiAlert v-if="imprecise.length" tone="warning" class="mb-2">
                        {{ imprecise.length }} pedido{{ imprecise.length === 1 ? '' : 's' }} sin ubicación exacta (solo el centro del distrito o nada). Fija el pin para que la ruta y la ETA salgan bien.
                    </UiAlert>
                    <p v-else class="text-sm text-success">Todos los pedidos tienen ubicación exacta.</p>
                    <div v-if="imprecise.length" class="max-h-56 divide-y divide-line overflow-y-auto rounded-lg border border-line">
                        <div v-for="order in imprecise" :key="order.id" class="flex items-center justify-between gap-2 p-2.5">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-fg">#{{ order.id }} · {{ order.client_name }}</p>
                                <p class="truncate text-xs text-fg-muted">{{ order.district }} · {{ order.address }}</p>
                            </div>
                            <UiButton size="xs" variant="soft" :icon="MapPin" @click="pinning = order">Fijar pin</UiButton>
                        </div>
                    </div>
                </div>
            </div>
        </UiCard>

        <UiCard title="Salidas del calendario" :padded="false" class="mb-4">
            <UiEmpty v-if="!departures.length" :icon="CalendarClock" title="No hay salidas para esta fecha" description="Agrega un horario semanal o una salida excepcional desde Horarios de delivery." compact />
            <div v-else class="divide-y divide-line">
                <div v-for="departure in departures" :key="departure.source_type + '-' + departure.source_id" class="flex flex-wrap items-center justify-between gap-3 p-3">
                    <div class="min-w-0">
                        <p class="font-medium text-fg">{{ departure.name }} <span class="text-fg-subtle">· sale {{ departure.departure_time }}</span></p>
                        <p class="text-sm text-fg-muted">
                            Pedidos hasta {{ departure.cutoff_days_before ? 'el día anterior' : 'hoy' }} a las {{ departure.cutoff_time }}
                            <span v-if="departure.max_stops"> · máximo {{ departure.max_stops }} pedidos</span>
                        </p>
                    </div>
                    <div v-if="departure.run_id" class="flex items-center gap-2">
                        <UiBadge :tone="statusTone(departure.run_status)">{{ statusLabel(departure.run_status) }}</UiBadge>
                        <a :href="'#run-' + departure.run_id" class="text-sm font-medium text-accent hover:underline">Ver salida</a>
                    </div>
                    <UiButton v-else-if="departure.can_create" variant="primary" size="sm" :icon="Plus" @click="createRun(departure)">
                        Agregar al despacho
                    </UiButton>
                    <span v-else class="text-sm text-fg-subtle">La hora límite de pedidos ya pasó</span>
                </div>
            </div>
        </UiCard>

        <UiCard v-if="failedOrders.length" title="No entregados: por reprogramar" :padded="false" class="mb-4">
            <div class="divide-y divide-line">
                <div v-for="order in failedOrders" :key="order.id" class="flex flex-wrap items-start justify-between gap-3 p-3">
                    <div class="min-w-0">
                        <p class="font-medium text-fg">#{{ order.id }} · {{ order.client_name }} <span class="text-fg-subtle">· intento {{ order.attempts }}</span></p>
                        <p class="text-sm text-fg-muted">{{ order.district }} · {{ order.address }} · {{ order.phone }}</p>
                        <p class="mt-1 text-sm text-danger">{{ order.reason }}<span v-if="order.note" class="text-fg-muted"> · {{ order.note }}</span></p>
                        <p class="mt-1 text-xs text-fg-subtle">
                            <span v-if="order.run">{{ order.run }}</span><span v-if="order.courier"> · {{ order.courier }}</span><span v-if="order.failed_at"> · {{ new Date(order.failed_at).toLocaleString('es-PE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) }}</span>
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        <span class="text-sm font-medium text-fg">S/ {{ Number(order.total).toFixed(2) }}</span>
                        <UiButton size="xs" variant="primary" :icon="RotateCcw" @click="rescheduleOrder(order)">Reprogramar</UiButton>
                        <UiButton size="xs" variant="danger-soft" :icon="CircleSlash" @click="cancelFailedOrder(order)">Cancelar</UiButton>
                    </div>
                </div>
            </div>
        </UiCard>

        <div class="mb-4 grid gap-4 xl:grid-cols-2">
            <UiCard title="Pedidos disponibles" :padded="false">
                <template #actions>
                    <div class="relative w-full max-w-64">
                        <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-fg-subtle" />
                        <UiInput v-model="search" class="pl-9" placeholder="Buscar cliente, distrito o pedido" />
                    </div>
                </template>
                <UiEmpty v-if="!filteredOrders.length" :icon="Package" title="No hay pedidos aprobados disponibles" description="Los pedidos aprobados para delivery aparecerán aquí hasta que se programen." compact />
                <div v-else class="max-h-[34rem] divide-y divide-line overflow-y-auto">
                    <div v-for="order in filteredOrders" :key="order.id" class="flex items-start justify-between gap-3 p-3">
                        <div class="min-w-0">
                            <p class="font-medium text-fg">#{{ order.id }} · {{ order.client_name }}</p>
                            <p class="text-sm text-fg-muted">{{ order.district }} · {{ order.address }}</p>
                            <p class="mt-1 truncate text-xs text-fg-subtle">{{ order.details }}</p>
                            <p class="mt-1 text-xs text-fg-subtle">{{ order.phone }} <span v-if="order.seller">· {{ order.seller }}</span></p>
                            <p class="mt-1 text-xs" :class="needsPin(order) ? 'text-warning' : 'text-fg-subtle'">
                                <MapPin class="inline h-3 w-3" /> {{ order.location ? order.location.label : 'Sin ubicación' }}
                            </p>
                        </div>
                        <div class="shrink-0 text-right">
                            <p class="mb-2 text-sm font-medium text-fg">S/ {{ Number(order.total).toFixed(2) }}</p>
                            <div class="flex justify-end gap-1">
                                <UiButton size="xs" :variant="needsPin(order) ? 'soft' : 'ghost'" icon-only :icon="MapPin" :aria-label="needsPin(order) ? 'Fijar pin' : 'Corregir pin'" :title="needsPin(order) ? 'Fijar pin' : 'Corregir pin'" @click="pinning = order" />
                                <UiButton size="xs" variant="primary" :disabled="!runs.some(canAddOrder)" @click="openAssign(order)">Programar</UiButton>
                            </div>
                        </div>
                    </div>
                </div>
            </UiCard>

            <div class="space-y-4">
                <UiCard v-for="run in runs" :id="'run-' + run.id" :key="run.id" :padded="false">
                    <template #header>
                        <div class="flex flex-wrap items-center gap-2">
                            <span>{{ run.name }} · {{ run.departure_time }}</span>
                            <UiBadge :tone="statusTone(run.status)">{{ statusLabel(run.status) }}</UiBadge>
                        </div>
                    </template>
                    <div class="border-b border-line p-3">
                        <UiField label="Repartidor">
                            <select
                                :value="run.repartidor_id || ''"
                                :disabled="run.status !== 'planned'"
                                class="ui-input w-full"
                                @change="changeCourier(run, $event)"
                            >
                                <option value="">Sin asignar</option>
                                <option v-for="courier in couriers" :key="courier.id" :value="courier.id">{{ courier.name }}</option>
                            </select>
                        </UiField>
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                            <p class="text-sm text-fg-muted">
                                {{ run.order_count }} pedido{{ run.order_count === 1 ? '' : 's' }}
                                <span v-if="run.max_stops">· máximo {{ run.max_stops }}</span>
                                <span v-if="run.courier">· {{ run.courier }}</span>
                            </p>
                            <div class="flex items-center gap-2">
                                <span v-if="run.status === 'planned'" class="text-xs text-fg-subtle">{{ startHint(run) }}</span>
                                <UiButton v-if="run.status === 'planned'" variant="primary" size="sm" :icon="Play" :disabled="!run.can_start" @click="startRun(run)">Iniciar salida</UiButton>
                                <p v-else-if="run.started_at" class="text-xs text-fg-muted">Inició {{ new Date(run.started_at).toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' }) }}</p>
                                <UiButton v-if="run.status === 'in_route'" size="sm" variant="secondary" :icon="Flag" @click="finishRun(run)">Terminar salida</UiButton>
                                <UiButton v-if="run.order_count" :href="route('delivery.dispatch.runs.manifest', run.id)" external target="_blank" rel="noopener" size="sm" variant="ghost" :icon="Printer" title="Hoja de ruta imprimible">Hoja de ruta</UiButton>
                            </div>
                        </div>
                    </div>
                    <UiEmpty v-if="!run.orders.length" :icon="Package" title="Aún no hay pedidos" description="Agrega pedidos aprobados a esta salida." compact />
                    <div v-else class="divide-y divide-line">
                        <div v-for="order in run.orders" :key="order.id" class="flex items-start justify-between gap-3 p-3">
                            <div class="min-w-0">
                                <p class="font-medium text-fg">#{{ order.id }} · {{ order.client_name }} <span v-if="order.window_start" class="text-fg-subtle">· {{ order.window_start }}–{{ order.window_end }}</span></p>
                                <p class="text-sm text-fg-muted">{{ order.district }} · {{ order.address }}</p>
                                <p class="mt-1 truncate text-xs text-fg-subtle">{{ order.details }}</p>
                                <p v-if="needsPin(order)" class="mt-1 text-xs text-warning"><MapPin class="inline h-3 w-3" /> {{ order.location ? 'Ubicación aproximada' : 'Sin ubicación' }}</p>
                            </div>
                            <div class="flex shrink-0 items-center gap-2">
                                <UiButton v-if="run.status !== 'completed' && run.status !== 'cancelled'" size="xs" :variant="needsPin(order) ? 'soft' : 'ghost'" icon-only :icon="MapPin" :aria-label="needsPin(order) ? 'Fijar pin' : 'Corregir pin'" @click="pinning = order" />
                                <UiBadge v-if="run.status !== 'planned'" :tone="orderBadge(order).tone">{{ orderBadge(order).text }}</UiBadge>
                                <span class="text-sm font-medium text-fg">S/ {{ Number(order.total).toFixed(2) }}</span>
                                <UiButton v-if="run.status === 'planned'" size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Retirar pedido" @click="removeOrder(run, order)" />
                            </div>
                        </div>
                    </div>
                </UiCard>
                <UiEmpty v-if="!runs.length" :icon="Truck" title="Todavía no hay salidas en despacho" description="Agrega una de las salidas disponibles para comenzar a organizar los pedidos." compact />
            </div>
        </div>

        <div v-if="showAssign && selectedOrder" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" @click.self="showAssign = false">
            <UiCard class="w-full max-w-lg" :padded="false">
                <template #header>
                    <div class="flex items-center justify-between gap-3">
                        <span>Programar pedido #{{ selectedOrder.id }}</span>
                        <UiButton size="xs" variant="ghost" icon-only :icon="X" aria-label="Cerrar" @click="showAssign = false" />
                    </div>
                </template>
                <form class="space-y-4 p-4" @submit.prevent="assignOrder">
                    <p class="text-sm text-fg-muted">{{ selectedOrder.client_name }} · {{ selectedOrder.district }} · {{ selectedOrder.address }}</p>
                    <UiField label="Salida programada" :error="orderForm.errors.run">
                        <select v-model.number="orderForm.run_id" class="ui-input w-full" required>
                            <option :value="null" disabled>Elige una salida disponible</option>
                            <option v-for="run in runs.filter(canAddOrder)" :key="run.id" :value="run.id">
                                {{ run.name }} · {{ run.departure_time }} · {{ run.order_count }} pedidos
                            </option>
                        </select>
                    </UiField>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <UiField label="Ventana de entrega desde" :error="orderForm.errors.delivery_window_start" hint="Opcional">
                            <UiInput v-model="orderForm.delivery_window_start" type="time" />
                        </UiField>
                        <UiField label="Ventana hasta" :error="orderForm.errors.delivery_window_end" hint="Opcional; debe ser posterior">
                            <UiInput v-model="orderForm.delivery_window_end" type="time" />
                        </UiField>
                    </div>
                    <UiAlert v-if="orderForm.errors.order" tone="warning">{{ orderForm.errors.order }}</UiAlert>
                </form>
                <template #footer>
                    <div class="flex justify-end gap-2">
                        <UiButton variant="ghost" :icon="X" @click="showAssign = false">Cancelar</UiButton>
                        <UiButton variant="primary" :icon="Package" :loading="orderForm.processing" :disabled="!orderForm.run_id" @click="assignOrder">Programar pedido</UiButton>
                    </div>
                </template>
            </UiCard>
        </div>
        <UiModal :show="Boolean(loading)" :title="loading ? 'Iniciar ' + loading.name : ''" description="Marca los pedidos que subieron al vehículo. Los que no marques vuelven a «Pedidos disponibles»." @close="loading = null">
            <div v-if="loading" class="space-y-2">
                <div v-for="order in loading.orders" :key="order.id" class="rounded-lg border border-line p-2.5">
                    <UiCheckbox v-model="loadedIds" :value="order.id" :label="'#' + order.id + ' · ' + order.client_name" :description="order.district + ' · S/ ' + Number(order.total).toFixed(2)" />
                </div>
                <UiAlert v-if="startForm.errors.run || startForm.errors.repartidor_id" tone="warning">{{ startForm.errors.run || startForm.errors.repartidor_id }}</UiAlert>
            </div>
            <template #footer>
                <UiButton variant="ghost" @click="loading = null">Cancelar</UiButton>
                <UiButton variant="primary" :icon="Play" :loading="startForm.processing" :disabled="!loadedIds.length" @click="confirmStart">Confirmar carga e iniciar</UiButton>
            </template>
        </UiModal>
        <PinOrderModal v-if="pinning" :order="pinning" @close="pinning = null" @saved="onPinned" />
    </AuthenticatedLayout>
</template>
