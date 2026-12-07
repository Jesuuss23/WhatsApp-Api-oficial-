<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import axios from 'axios';
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    ArrowDown, ArrowUp, Banknote, Bike, Camera, CheckCircle2, CloudOff, CloudUpload, LogIn, MapPin, MessageSquare, Navigation,
    CircleSlash, Flag, Package, PartyPopper, Phone, Route as RouteIcon, Trash2, User, Wallet, Wand2, X,
} from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiInput, UiModal } from '@/Components/ui';
import { money } from '@/lib/format';
import DeliveryMap from '@/Components/Map/DeliveryMap.vue';
import { discard, discardArrival, enableOfflinePage, enqueue, enqueueArrival, flush, queueState, startSync } from '@/lib/offlineDeliveries';

const props = defineProps({
    orders: Array,
    repartidores: Array,
    selectedRepartidorId: { type: Number, default: null },
    routePlan: Object,
    day: { type: Object, default: null },
    canSettle: Boolean,
    activeRun: { type: Object, default: null },
    failureReasons: { type: Array, default: () => [] },
});

const page = usePage();
const isRepartidor = computed(() => page.props.auth?.rol === 'Repartidor');

// ---------------------------------------------------------------------
// Entregas pendientes de subir (sin señal)
// ---------------------------------------------------------------------
const queuedIds = computed(() => new Set(queueState.items.map((i) => i.orderId)));
const queuedFailedIds = computed(() => new Set(queueState.items.filter((i) => i.kind === 'failed').map((i) => i.orderId)));
const visibleOrders = computed(() => [...props.orders].sort((a, b) => queuedIds.value.has(a.id) - queuedIds.value.has(b.id)));
const pending = computed(() => props.orders.filter((o) => !queuedIds.value.has(o.id)).length);
const queuedArrivalIds = computed(() => new Set(queueState.arrivalItems.map((i) => i.orderId)));
const pendingUploads = computed(() => queueState.items.length + queueState.arrivalItems.length);
const reloadData = () => navigator.onLine && router.reload({ only: ['orders', 'day', 'routePlan', 'repartidores', 'activeRun'] });

onMounted(() => {
    if (!isRepartidor.value) return;
    startSync(reloadData);
    enableOfflinePage(page.version);
});

// Mapa de la ruta (se abre a pedido: sin señal los mapas no cargan).
const showMap = ref(false);
const myPosition = ref(null);
const mapStops = computed(() => (props.orders ?? []).filter((o) => o.location).map((o, i) => ({
    id: o.id, lat: o.location.lat, lng: o.location.lng, number: i + 1,
    label: `#${o.id} · ${o.client_name}`, detail: [o.address, o.district].filter(Boolean).join(' · '),
    approximate: o.location.approximate, done: !!o.arrived_at,
})));

const locationSharing = ref(false);
const locationError = ref(null);
const currentLocationAt = ref(props.activeRun?.last_location_at ?? null);
let locationTimer = null;

function reportLocation() {
    if (!locationSharing.value || !props.activeRun || !navigator.geolocation) return;
    navigator.geolocation.getCurrentPosition(async (position) => {
        try {
            const response = await axios.post(route('delivery.runs.location', props.activeRun.id), {
                latitude: position.coords.latitude,
                longitude: position.coords.longitude,
                accuracy: position.coords.accuracy,
            }, { headers: { Accept: 'application/json' }, timeout: 15000 });
            currentLocationAt.value = response.data.last_location_at;
            myPosition.value = { lat: position.coords.latitude, lng: position.coords.longitude, label: 'Tú' };
            locationError.value = null;
        } catch {
            locationError.value = 'No se pudo actualizar la ubicación. Se intentará de nuevo.';
        }
    }, (error) => {
        if (error.code === 1) {
            stopLocationSharing();
            locationError.value = 'Permite el acceso a la ubicación en el navegador para compartirla.';
            return;
        }
        locationError.value = 'No se pudo leer la ubicación del teléfono. Revisa el GPS y vuelve a intentar.';
    }, { enableHighAccuracy: true, maximumAge: 15000, timeout: 20000 });
}

function startLocationSharing() {
    if (!props.activeRun) return;
    if (!navigator.geolocation) {
        locationError.value = 'Este navegador no permite compartir la ubicación.';
        return;
    }
    locationSharing.value = true;
    locationError.value = null;
    reportLocation();
    locationTimer = window.setInterval(reportLocation, 30000);
}

function stopLocationSharing(notifyServer = true) {
    if (locationTimer) window.clearInterval(locationTimer);
    locationTimer = null;
    const runId = props.activeRun?.id;
    locationSharing.value = false;
    if (notifyServer && runId && navigator.onLine) {
        axios.delete(route('delivery.runs.location.stop', runId), { headers: { Accept: 'application/json' } })
            .then(() => { currentLocationAt.value = null; })
            .catch(() => { locationError.value = 'No se pudo borrar la última ubicación. Deja de compartir y vuelve a intentar.'; });
    }
}

watch(() => [props.activeRun?.id, props.activeRun?.last_location_at], ([id]) => {
    currentLocationAt.value = props.activeRun?.last_location_at ?? null;
    if (!id) stopLocationSharing(false);
});

onBeforeUnmount(() => stopLocationSharing(false));

function timeText(value) {
    if (!value) return '';
    return new Date(value).toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' });
}

async function currentLocation() {
    if (!navigator.geolocation) return {};
    return new Promise((resolve) => {
        navigator.geolocation.getCurrentPosition((position) => resolve({
            latitude: position.coords.latitude,
            longitude: position.coords.longitude,
            accuracy: position.coords.accuracy,
        }), () => resolve({}), { enableHighAccuracy: true, maximumAge: 60000, timeout: 5000 });
    });
}

const arrivalSending = ref(null);
const arrivalError = ref(null);

async function markArrived(order) {
    arrivalSending.value = order.id;
    arrivalError.value = null;
    try {
        const location = await currentLocation();
        await enqueueArrival({
            orderId: order.id,
            clientName: order.client_name,
            arrivedAt: new Date().toISOString(),
            ...location,
        });
        if (navigator.onLine) reloadData();
    } catch {
        arrivalError.value = 'No se pudo guardar la llegada en el teléfono. Intenta de nuevo.';
    } finally {
        arrivalSending.value = null;
    }
}

// ---------------------------------------------------------------------
// No entregado
// ---------------------------------------------------------------------
const failing = ref(null);
const failReason = ref('');
const failNote = ref('');
const failError = ref(null);
const failSending = ref(false);

function openFailure(order) {
    failing.value = order;
    failReason.value = '';
    failNote.value = '';
    failError.value = null;
}

async function confirmFailure() {
    if (!failReason.value) return (failError.value = 'Elige el motivo.');
    if (failReason.value === 'otro' && !failNote.value.trim()) return (failError.value = 'Cuenta brevemente qué pasó.');
    failSending.value = true;
    try {
        await enqueueFailure({ orderId: failing.value.id, clientName: failing.value.client_name, reason: failReason.value, note: failNote.value.trim() });
        failing.value = null;
        if (active.value) toggle(null);
    } catch {
        failError.value = 'No se pudo guardar en el teléfono. Intenta de nuevo.';
    } finally {
        failSending.value = false;
    }
}

function finishRun() {
    if (!props.activeRun) return;
    if (!confirm('¿Terminar la salida? Los pedidos que no entregaste quedarán como «No entregado» para que despacho los reprograme.')) return;
    router.post(route('delivery.runs.finish', props.activeRun.id), {}, { preserveScroll: true });
}

// ---------------------------------------------------------------------
// Confirmar entrega
// ---------------------------------------------------------------------
const active = ref(null);
const evidence = ref(null);
const preview = ref(null);
const cashAmount = ref(null);
const note = ref('');
const sending = ref(false);
const error = ref(null);

function toggle(order) {
    active.value = active.value === order?.id ? null : order?.id ?? null;
    evidence.value = null;
    if (preview.value) URL.revokeObjectURL(preview.value);
    preview.value = null;
    cashAmount.value = order?.payment.on_delivery ? order.total : null;
    note.value = '';
    error.value = null;
}

function pick(e) {
    const file = e.target.files?.[0] ?? null;
    evidence.value = file;
    if (preview.value) URL.revokeObjectURL(preview.value);
    preview.value = file ? URL.createObjectURL(file) : null;
}

async function complete(order) {
    if (!evidence.value) return (error.value = 'Toma o elige la foto de la entrega.');
    if (order.payment.on_delivery && (cashAmount.value === null || cashAmount.value === '' || Number(cashAmount.value) < 0)) {
        return (error.value = 'Escribe cuánto cobraste en efectivo.');
    }
    sending.value = true;
    error.value = null;
    try {
        if (!order.arrived_at && !queuedArrivalIds.value.has(order.id)) {
            const location = await currentLocation();
            await enqueueArrival({
                orderId: order.id,
                clientName: order.client_name,
                arrivedAt: new Date().toISOString(),
                ...location,
            });
        }
        await enqueue({
            orderId: order.id,
            clientName: order.client_name,
            file: evidence.value,
            cashAmount: order.payment.on_delivery ? Number(cashAmount.value) : null,
            note: note.value,
        });
        toggle(null);
    } catch {
        error.value = 'No se pudo guardar la entrega en el teléfono. Intenta de nuevo.';
    } finally {
        sending.value = false;
    }
}

async function retryNow() {
    const n = await flush();
    if (n) reloadData();
}

// ---------------------------------------------------------------------
// Ruta
// ---------------------------------------------------------------------
const courierParam = computed(() => (props.selectedRepartidorId ? { repartidor_id: props.selectedRepartidorId } : {}));
const optimizing = ref(false);
function optimize() {
    optimizing.value = true;
    router.post(route('delivery.optimize'), courierParam.value, { preserveScroll: true, onFinish: () => (optimizing.value = false) });
}
function move(order, direction) {
    router.post(route('delivery.move', order.id), { direction }, { preserveScroll: true, only: ['orders', 'routePlan'] });
}
const sourceLabel = { whatsapp: 'ubicación del cliente', enlace: 'enlace de la dirección', manual: 'ubicación fijada', distrito: 'aprox. por distrito' };
</script>

<template>
    <AuthenticatedLayout title="Repartos">
        <PageHeader :title="isRepartidor ? 'Mis repartos' : 'Repartos'" :description="isRepartidor ? 'Tus entregas en el orden sugerido. Funciona aunque se vaya la señal.' : 'Ruta y entregas de cada repartidor.'">
            <UiBadge v-if="isRepartidor && !queueState.online" tone="warning" :icon="CloudOff">Sin señal</UiBadge>
            <UiBadge tone="primary" :icon="Package">{{ pending }} por entregar</UiBadge>
            <UiButton v-if="canSettle" :href="route('delivery.dispatch')" size="sm">Despacho</UiButton>
            <UiButton v-if="canSettle" :href="route('delivery.schedules')" size="sm">Horarios</UiButton>
            <UiButton v-if="canSettle" :href="route('delivery.settlement')" :icon="Wallet" size="sm">Caja del día</UiButton>
        </PageHeader>

        <!-- Entregas guardadas en el teléfono -->
        <UiAlert v-if="isRepartidor && (queueState.items.length || queueState.arrivalItems.length)" :tone="queueState.needsLogin ? 'danger' : 'warning'" class="mb-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-medium">
                    <template v-if="queueState.needsLogin">Tu sesión venció: entra de nuevo para subir {{ pendingUploads }} elemento(s) pendiente(s).</template>
                    <template v-else-if="queueState.syncing">Subiendo {{ pendingUploads }} elemento(s)…</template>
                    <template v-else>{{ queueState.items.length }} entrega(s) o «no entregado» y {{ queueState.arrivalItems.length }} llegada(s) guardadas en el teléfono. Se suben solas cuando vuelva la señal.</template>
                </p>
                <UiButton v-if="queueState.needsLogin" size="sm" :icon="LogIn" :href="route('login')">Entrar</UiButton>
                <UiButton v-else size="sm" :loading="queueState.syncing" @click="retryNow">Subir ahora</UiButton>
            </div>
            <ul v-if="queueState.items.some((i) => i.error)" class="mt-2 space-y-1 text-xs">
                <li v-for="i in queueState.items.filter((x) => x.error)" :key="i.ref" class="flex items-center justify-between gap-2">
                    <span>#{{ i.orderId }} {{ i.clientName }}: {{ i.error }}</span>
                    <button type="button" class="inline-flex items-center gap-1 underline" @click="discard(i.ref)"><Trash2 class="h-3 w-3" />Descartar</button>
                </li>
            </ul>
            <ul v-if="queueState.arrivalItems.some((i) => i.error)" class="mt-2 space-y-1 text-xs">
                <li v-for="i in queueState.arrivalItems.filter((x) => x.error)" :key="i.ref" class="flex items-center justify-between gap-2">
                    <span>#{{ i.orderId }} {{ i.clientName }}: {{ i.error }}</span>
                    <button type="button" class="inline-flex items-center gap-1 underline" @click="discardArrival(i.ref)"><Trash2 class="h-3 w-3" />Descartar llegada</button>
                </li>
            </ul>
        </UiAlert>

        <!-- Caja del repartidor -->
        <div v-if="day && isRepartidor" class="mb-4 grid grid-cols-3 gap-2">
            <div class="rounded-xl border border-line bg-surface p-3 shadow-card">
                <p class="text-2xs text-fg-subtle">Entregados hoy</p>
                <p class="text-lg font-semibold tabular-nums text-fg">{{ day.delivered }}</p>
            </div>
            <div class="rounded-xl border border-line bg-surface p-3 shadow-card">
                <p class="text-2xs text-fg-subtle">Efectivo cobrado</p>
                <p class="text-lg font-semibold tabular-nums text-fg">{{ money(day.collected) }}</p>
            </div>
            <div class="rounded-xl border border-line bg-surface p-3 shadow-card">
                <p class="text-2xs text-fg-subtle">Caja</p>
                <p class="text-sm font-semibold" :class="day.settlement ? 'text-success' : 'text-fg-muted'">{{ day.settlement ? 'Cerrada' : 'Abierta' }}</p>
            </div>
        </div>

        <UiCard v-if="isRepartidor && activeRun" title="Seguimiento de ruta" class="mb-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p class="font-medium text-fg">{{ activeRun.name }}</p>
                    <p class="text-xs text-fg-muted">Comparte tu ubicación con despacho mientras esta salida esté en curso.</p>
                    <p v-if="currentLocationAt" class="mt-1 text-xs text-fg-subtle">Último punto enviado: {{ timeText(currentLocationAt) }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <UiButton :variant="locationSharing ? 'secondary' : 'primary'" :icon="MapPin" @click="locationSharing ? stopLocationSharing() : startLocationSharing()">
                        {{ locationSharing ? 'Dejar de compartir' : 'Compartir ubicación' }}
                    </UiButton>
                    <UiButton variant="secondary" :icon="Flag" :disabled="!queueState.online" @click="finishRun">Terminar salida</UiButton>
                </div>
            </div>
            <UiAlert v-if="locationError" tone="warning" class="mt-3">{{ locationError }}</UiAlert>
        </UiCard>

        <!-- Repartidores (supervisor) -->
        <UiCard v-if="repartidores.length" title="Repartidores" class="mb-4">
            <div class="grid grid-cols-2 gap-2 md:grid-cols-4">
                <Link
                    v-for="rep in repartidores"
                    :key="rep.id"
                    :href="route('delivery.index', { repartidor_id: rep.id })"
                    preserve-scroll
                    :class="['flex items-center justify-between gap-2 rounded-lg border px-3 py-2.5 text-sm transition', selectedRepartidorId === rep.id ? 'border-primary bg-primary-soft text-primary' : 'border-line hover:bg-subtle']"
                >
                    <span class="flex min-w-0 items-center gap-2 font-medium"><Bike class="h-4 w-4 shrink-0" /><span class="truncate">{{ rep.name }}</span></span>
                    <UiBadge :tone="rep.pending_count ? 'warning' : 'neutral'" size="xs">{{ rep.pending_count }}</UiBadge>
                </Link>
            </div>
        </UiCard>

        <!-- Ruta -->
        <UiCard v-if="orders.length" class="mb-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <p class="flex items-center gap-2 text-sm font-semibold text-fg"><RouteIcon class="h-4 w-4 text-primary" />Ruta sugerida · {{ orders.length }} paradas</p>
                    <p class="text-xs text-fg-subtle">
                        <span v-if="routePlan.km">Unos {{ routePlan.km }} km en línea recta. </span>
                        {{ routePlan.depot ? 'Desde el punto de partida, por cercanía.' : 'Por cercanía entre paradas.' }}
                        <span v-if="routePlan.approximate"> {{ routePlan.approximate }} con ubicación aproximada por distrito.</span>
                        <span v-if="routePlan.unknown"> {{ routePlan.unknown }} sin ubicación (al final).</span>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <UiButton v-for="l in routePlan.links" :key="l.url" :href="l.url" external target="_blank" rel="noopener" variant="primary" :icon="Navigation" size="sm">{{ l.label }} en Google Maps</UiButton>
                    <UiButton size="sm" :icon="Wand2" :loading="optimizing" :disabled="!queueState.online" @click="optimize">Reordenar</UiButton>
                    <UiButton v-if="mapStops.length" size="sm" :icon="MapPin" :disabled="!queueState.online" @click="showMap = !showMap">{{ showMap ? 'Ocultar mapa' : 'Ver mapa' }}</UiButton>
                </div>
            </div>
            <DeliveryMap v-if="showMap" class="mt-3" :stops="mapStops" :courier="myPosition" :depot="routePlan.depot_point" height="18rem" />
        </UiCard>

        <div v-if="orders.length" class="space-y-3">
            <UiCard v-for="(order, idx) in visibleOrders" :key="order.id" :padded="false" :class="queuedIds.has(order.id) && 'opacity-60'">
                <div class="flex items-start gap-3 border-b border-line px-4 py-3">
                    <span class="mt-0.5 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-bold text-primary-fg tabular-nums">{{ idx + 1 }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="text-xs text-fg-subtle">Pedido #{{ order.id }} · {{ order.district }}</p>
                        <p class="truncate font-semibold text-fg">{{ order.client_name }}</p>
                    </div>
                    <div class="shrink-0 text-right">
                        <p class="font-semibold tabular-nums text-fg">{{ money(order.total) }}</p>
                        <UiBadge v-if="queuedFailedIds.has(order.id)" tone="danger" size="xs" :icon="CloudUpload">No entregado · por subir</UiBadge>
                        <UiBadge v-else-if="queuedIds.has(order.id)" tone="warning" size="xs" :icon="CloudUpload">Entregado · por subir</UiBadge>
                        <div v-else-if="!queueState.items.length || !isRepartidor" class="mt-0.5 flex justify-end gap-0.5">
                            <button type="button" class="rounded p-1 text-fg-subtle hover:bg-subtle disabled:opacity-30" :disabled="idx === 0 || !queueState.online" aria-label="Subir parada" @click="move(order, 'up')"><ArrowUp class="h-4 w-4" /></button>
                            <button type="button" class="rounded p-1 text-fg-subtle hover:bg-subtle disabled:opacity-30" :disabled="idx === orders.length - 1 || !queueState.online" aria-label="Bajar parada" @click="move(order, 'down')"><ArrowDown class="h-4 w-4" /></button>
                        </div>
                    </div>
                </div>

                <dl class="space-y-2 px-4 py-3 text-sm">
                    <div class="flex gap-2"><Package class="mt-0.5 h-4 w-4 shrink-0 text-fg-subtle" /><dd class="text-fg">{{ order.order_details }}</dd></div>
                    <div class="flex gap-2">
                        <MapPin class="mt-0.5 h-4 w-4 shrink-0 text-fg-subtle" />
                        <dd class="min-w-0 break-words text-fg">
                            {{ order.address }}
                            <span v-if="order.reference" class="block text-xs text-fg-muted">Ref.: {{ order.reference }}</span>
                            <span v-if="order.delivery_run" class="block text-xs text-fg-muted">Salida: {{ order.delivery_run.name }} · {{ order.delivery_run.departure_time }}</span>
                            <span v-if="order.delivery_window_start && order.delivery_window_end" class="block text-xs text-fg-muted">Entregar entre {{ order.delivery_window_start }} y {{ order.delivery_window_end }}</span>
                            <span v-if="order.estimated_at" :class="['block text-xs', order.eta_overdue || order.eta_window_risk ? 'text-danger' : 'text-fg-muted']">
                                ETA aprox. {{ timeText(order.estimated_at) }}
                                <span v-if="order.eta_overdue">· retraso estimado mayor a 10 min</span>
                                <span v-else-if="order.eta_window_risk">· fuera de la ventana</span>
                                <span v-if="order.eta_location_approximate">· ubicación por distrito</span>
                            </span>
                            <span v-if="order.location" class="block text-2xs text-fg-subtle">Ubicación: {{ sourceLabel[order.location.source] || order.location.source }}</span>
                        </dd>
                    </div>
                    <div class="flex gap-2"><Phone class="mt-0.5 h-4 w-4 shrink-0 text-fg-subtle" /><dd><a :href="'tel:' + order.phone" class="ui-link font-medium">{{ order.phone }}</a></dd></div>
                    <div class="flex gap-2">
                        <Banknote class="mt-0.5 h-4 w-4 shrink-0 text-fg-subtle" />
                        <dd class="text-fg">
                            <template v-if="order.payment.on_delivery">{{ order.payment.title || 'Efectivo' }} · <strong class="text-warning">cobrar {{ money(order.total) }}</strong></template>
                            <template v-else>{{ order.payment.title || 'No especificado' }} · ya pagado</template>
                        </dd>
                    </div>
                    <div v-if="!isRepartidor" class="flex gap-2 text-xs text-fg-muted"><User class="h-4 w-4 shrink-0 text-fg-subtle" /><dd>Vendió {{ order.seller || 'la IA' }}</dd></div>
                </dl>

                <div v-if="isRepartidor && !queuedIds.has(order.id)" class="space-y-2 border-t border-line bg-subtle/50 px-4 py-3">
                    <div class="mb-2 flex flex-wrap items-center gap-2">
                        <UiBadge v-if="order.arrived_at" tone="success" :icon="MapPin">Llegada {{ timeText(order.arrived_at) }}</UiBadge>
                        <UiBadge v-else-if="queuedArrivalIds.has(order.id)" tone="warning" :icon="MapPin">Llegada guardada · esperando señal</UiBadge>
                        <UiButton v-else size="sm" variant="secondary" :icon="MapPin" :loading="arrivalSending === order.id" @click="markArrived(order)">Marcar llegada</UiButton>
                    </div>
                    <UiAlert v-if="arrivalError" tone="danger">{{ arrivalError }}</UiAlert>
                    <div class="grid grid-cols-2 gap-2">
                        <UiButton :icon="Navigation" block :href="order.maps_url" external target="_blank" rel="noopener">Ver mapa</UiButton>
                        <UiButton v-if="order.internal_conversation_id" :icon="MessageSquare" block :href="route('internal-chat.show', order.internal_conversation_id)">Chat asesor</UiButton>
                        <UiButton v-else :icon="Phone" block external :href="'tel:' + order.phone">Llamar</UiButton>
                    </div>
                    <UiButton :variant="active === order.id ? 'secondary' : 'primary'" size="lg" block :icon="active === order.id ? X : CheckCircle2" @click="toggle(order)">
                        {{ active === order.id ? 'Cancelar' : 'Marcar como entregado' }}
                    </UiButton>
                    <UiButton v-if="order.status === 'en_ruta' && active !== order.id" variant="danger-soft" block :icon="CircleSlash" @click="openFailure(order)">No entregado</UiButton>

                    <div v-if="active === order.id" class="space-y-3 rounded-lg border border-line bg-surface p-3">
                        <label class="flex cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed border-line-strong p-4 text-center text-sm text-fg-muted hover:bg-subtle">
                            <img v-if="preview" :src="preview" alt="Foto de la entrega" class="max-h-48 rounded-md object-contain" />
                            <template v-else><Camera class="h-6 w-6" /> Tomar foto de la entrega</template>
                            <input type="file" accept="image/*" capture="environment" class="sr-only" @change="pick" />
                        </label>
                        <div v-if="order.payment.on_delivery">
                            <label class="mb-1 block text-xs font-medium text-fg-muted" :for="'cash-' + order.id">Efectivo cobrado (S/)</label>
                            <UiInput :id="'cash-' + order.id" v-model.number="cashAmount" type="number" inputmode="decimal" step="0.10" min="0" />
                            <p v-if="cashAmount !== null && Number(cashAmount) !== order.total" class="mt-1 text-xs text-warning">Diferente al total ({{ money(order.total) }}): explica en la nota.</p>
                        </div>
                        <UiInput v-model="note" maxlength="255" placeholder="Nota (opcional): dejé con el portero, pagó con sencillo…" />
                        <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
                        <UiButton variant="primary" block :loading="sending" @click="complete(order)">Confirmar entrega</UiButton>
                        <p v-if="!queueState.online" class="text-center text-2xs text-fg-subtle">Sin señal: se guarda en el teléfono y se sube al volver la conexión.</p>
                    </div>
                </div>
            </UiCard>
        </div>

        <UiCard v-else>
            <UiEmpty :icon="PartyPopper" :title="isRepartidor ? 'No tienes repartos pendientes' : 'Sin pedidos para mostrar'" :description="repartidores.length && !selectedRepartidorId ? 'Elige un repartidor para ver su ruta.' : null" />
        </UiCard>
        <UiModal :show="Boolean(failing)" :title="failing ? 'No entregado · #' + failing.id : ''" description="Despacho lo verá para reprogramarlo." size="sm" @close="failing = null">
            <div v-if="failing" class="space-y-3">
                <div class="space-y-1.5">
                    <label v-for="r in failureReasons" :key="r.value" class="flex cursor-pointer items-center gap-2.5 rounded-lg border border-line p-2.5 text-sm" :class="failReason === r.value && 'border-primary bg-primary-soft'">
                        <input v-model="failReason" type="radio" name="failure-reason" :value="r.value" class="ui-checkbox rounded-full" />
                        {{ r.label }}
                    </label>
                </div>
                <UiInput v-model="failNote" maxlength="255" :placeholder="failReason === 'otro' ? 'Qué pasó (obligatorio)' : 'Nota (opcional)'" />
                <UiAlert v-if="failError" tone="danger">{{ failError }}</UiAlert>
                <p v-if="!queueState.online" class="text-2xs text-fg-subtle">Sin señal: se guarda en el teléfono y se sube al volver la conexión.</p>
            </div>
            <template #footer>
                <UiButton variant="ghost" @click="failing = null">Volver</UiButton>
                <UiButton variant="danger" :icon="CircleSlash" :loading="failSending" @click="confirmFailure">Registrar</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
