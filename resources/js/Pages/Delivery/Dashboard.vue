<script setup>
import axios from 'axios';
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { Banknote, Camera, CheckCircle2, MapPin, MessageSquare, Navigation, Package, Phone, PartyPopper, User, Bike, X } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiEmpty } from '@/Components/ui';
import { money, statusOf } from '@/lib/format';

const props = defineProps({
    orders: Array,
    repartidores: Array,
    selectedRepartidorId: Number,
});

const page = usePage();
const isRepartidor = computed(() => page.props.auth?.rol === 'Repartidor');

const active = ref(null);
const evidence = ref(null);
const preview = ref(null);
const cashReceived = ref(false);
const sending = ref(false);
const error = ref(null);

function toggle(orderId) {
    active.value = active.value === orderId ? null : orderId;
    evidence.value = null;
    preview.value = null;
    cashReceived.value = false;
    error.value = null;
}

function pick(e) {
    const file = e.target.files?.[0] ?? null;
    evidence.value = file;
    if (preview.value) URL.revokeObjectURL(preview.value);
    preview.value = file ? URL.createObjectURL(file) : null;
}

async function complete(order) {
    if (!evidence.value) {
        error.value = 'Toma o elige la foto de la entrega.';
        return;
    }
    if (order.payment_method?.type === 'efectivo' && !cashReceived.value) {
        error.value = 'Confirma que recibiste el pago en efectivo.';
        return;
    }
    const data = new FormData();
    data.append('evidence', evidence.value);
    if (cashReceived.value) data.append('cash_received', '1');
    sending.value = true;
    error.value = null;
    try {
        await axios.post(route('delivery.complete', order.id), data);
        toggle(null);
        router.reload({ only: ['orders', 'repartidores'] });
    } catch (e) {
        error.value = e.response?.data?.message || 'No se pudo registrar la entrega. Intenta de nuevo.';
    } finally {
        sending.value = false;
    }
}

function openMaps(address, district) {
    if (/^https?:\/\//i.test(address)) {
        window.open(address, '_blank', 'noopener');
        return;
    }
    const clean = (address || '').replace(/https?:\/\/\S+/g, '').trim();
    const query = encodeURIComponent(`${clean}, ${district}, Lima, Perú`);
    window.open(`https://www.google.com/maps/search/?api=1&query=${query}`, '_blank', 'noopener');
}

const pending = computed(() => props.orders.filter((o) => o.status !== 'entregado').length);
</script>

<template>
    <AuthenticatedLayout title="Repartos">
        <PageHeader :title="isRepartidor ? 'Mis repartos' : 'Repartos'" :description="isRepartidor ? 'Pedidos asignados a ti para entregar hoy.' : 'Monitoreo de entregas por repartidor.'">
            <UiBadge tone="primary" :icon="Package">{{ pending }} por entregar</UiBadge>
        </PageHeader>

        <UiCard v-if="repartidores.length" title="Repartidores" class="mb-4">
            <div class="grid grid-cols-2 gap-2 md:grid-cols-4">
                <Link
                    v-for="rep in repartidores"
                    :key="rep.id"
                    :href="route('delivery.index', { repartidor_id: rep.id })"
                    preserve-scroll
                    :class="[
                        'flex items-center justify-between gap-2 rounded-lg border px-3 py-2.5 text-sm transition',
                        selectedRepartidorId === rep.id ? 'border-primary bg-primary-soft text-primary' : 'border-line hover:bg-subtle',
                    ]"
                >
                    <span class="flex min-w-0 items-center gap-2 font-medium"><Bike class="h-4 w-4 shrink-0" /><span class="truncate">{{ rep.name }}</span></span>
                    <UiBadge :tone="rep.pending_count ? 'warning' : 'neutral'" size="xs">{{ rep.pending_count }}</UiBadge>
                </Link>
            </div>
        </UiCard>

        <div v-if="orders.length" class="space-y-3">
            <UiCard v-for="order in orders" :key="order.id" :padded="false">
                <div class="flex items-start justify-between gap-3 border-b border-line px-4 py-3">
                    <div class="min-w-0">
                        <p class="text-xs text-fg-subtle">Pedido #{{ order.id }}</p>
                        <p class="truncate font-semibold text-fg">{{ order.client_name }}</p>
                    </div>
                    <div class="shrink-0 text-right">
                        <p class="font-semibold tabular-nums text-fg">{{ money(order.total) }}</p>
                        <UiBadge :tone="statusOf(order.status).tone" size="xs" dot>{{ statusOf(order.status).label }}</UiBadge>
                    </div>
                </div>

                <dl class="space-y-2 px-4 py-3 text-sm">
                    <div class="flex gap-2"><Package class="mt-0.5 h-4 w-4 shrink-0 text-fg-subtle" /><dd class="text-fg">{{ order.order_details }}</dd></div>
                    <div class="flex gap-2">
                        <MapPin class="mt-0.5 h-4 w-4 shrink-0 text-fg-subtle" />
                        <dd class="text-fg">{{ order.address }} <span class="text-fg-muted">· {{ order.district }}</span><span v-if="order.reference" class="block text-xs text-fg-muted">Ref.: {{ order.reference }}</span></dd>
                    </div>
                    <div class="flex gap-2"><Phone class="mt-0.5 h-4 w-4 shrink-0 text-fg-subtle" /><dd><a :href="'tel:' + order.phone" class="ui-link font-medium">{{ order.phone }}</a></dd></div>
                    <div class="flex gap-2">
                        <Banknote class="mt-0.5 h-4 w-4 shrink-0 text-fg-subtle" />
                        <dd class="text-fg">
                            <template v-if="order.payment_method?.type === 'efectivo'">Efectivo · <strong class="text-warning">cobrar {{ money(order.total) }}</strong></template>
                            <template v-else>{{ order.payment_method?.title || 'No especificado' }}</template>
                        </dd>
                    </div>
                    <div class="flex gap-2 text-xs text-fg-muted">
                        <User class="h-4 w-4 shrink-0 text-fg-subtle" />
                        <dd>Vendió {{ order.seller ? order.seller.name : 'la IA' }}<template v-if="order.repartidor && !isRepartidor"> · Reparte {{ order.repartidor.name }}</template></dd>
                    </div>
                </dl>

                <div v-if="isRepartidor && order.status !== 'entregado'" class="space-y-2 border-t border-line bg-subtle/50 px-4 py-3">
                    <div class="grid grid-cols-2 gap-2">
                        <UiButton :icon="Navigation" block @click="openMaps(order.address, order.district)">Ver mapa</UiButton>
                        <UiButton v-if="order.internal_conversation_id" :icon="MessageSquare" block :href="route('internal-chat.show', order.internal_conversation_id)">Chat asesor</UiButton>
                    </div>
                    <UiButton :variant="active === order.id ? 'secondary' : 'primary'" size="lg" block :icon="active === order.id ? X : CheckCircle2" @click="toggle(order.id)">
                        {{ active === order.id ? 'Cancelar' : 'Marcar como entregado' }}
                    </UiButton>

                    <div v-if="active === order.id" class="space-y-3 rounded-lg border border-line bg-surface p-3">
                        <label class="flex cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed border-line-strong p-4 text-center text-sm text-fg-muted hover:bg-subtle">
                            <img v-if="preview" :src="preview" alt="Foto de la entrega" class="max-h-48 rounded-md object-contain" />
                            <template v-else><Camera class="h-6 w-6" /> Tomar foto de la entrega</template>
                            <input type="file" accept="image/*" capture="environment" class="sr-only" @change="pick" />
                        </label>
                        <UiCheckbox v-if="order.payment_method?.type === 'efectivo'" v-model="cashReceived">Recibí {{ money(order.total) }} en efectivo</UiCheckbox>
                        <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
                        <UiButton variant="primary" block :loading="sending" @click="complete(order)">Confirmar entrega</UiButton>
                    </div>
                </div>
            </UiCard>
        </div>

        <UiCard v-else>
            <UiEmpty :icon="PartyPopper" :title="isRepartidor ? 'No tienes repartos pendientes' : 'Sin pedidos para mostrar'" :description="repartidores.length ? 'Elige un repartidor para ver sus pedidos.' : null" />
        </UiCard>
    </AuthenticatedLayout>
</template>
