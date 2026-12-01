<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { AlertOctagon, Banknote, Brain, CheckCheck, ClipboardList, Clock, CreditCard, MessageSquare, PartyPopper, Target, Truck, XCircle } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import OrderCardModal from '@/Components/OrderCardModal.vue';
import AssignDeliveryModal from '@/Components/AssignDeliveryModal.vue';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiTabs } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    alerts: Array,
    paymentMethods: Array,
});

const kinds = {
    pago_revision: { label: 'Validar comprobante', tone: 'warning', icon: CreditCard, bar: 'border-l-warning' },
    riesgo_reclamo: { label: 'Riesgo de reclamo · IA en pausa', tone: 'danger', icon: AlertOctagon, bar: 'border-l-danger' },
    default: { label: 'Oportunidad de venta', tone: 'success', icon: Target, bar: 'border-l-success' },
};
const kindOf = (a) => kinds[a.type] || kinds.default;

const filter = ref('pending');
const pendingCount = computed(() => props.alerts.filter((a) => !a.is_resolved).length);
const filters = computed(() => [
    { value: 'pending', label: 'Pendientes', count: pendingCount.value },
    { value: 'all', label: 'Todas' },
]);
const visible = computed(() => (filter.value === 'pending' ? props.alerts.filter((a) => !a.is_resolved) : props.alerts));

const showOrderModal = ref(false);
const selectedOrder = ref(null);
const showAssignModal = ref(false);
const selectedOrderForAssign = ref(null);

function openOrderModal(order) {
    selectedOrder.value = order;
    showOrderModal.value = true;
}
function openAssignModal(order) {
    selectedOrderForAssign.value = order;
    showAssignModal.value = true;
}

const busy = ref(null);
function post(name, alertId, confirmText) {
    if (confirmText && !confirm(confirmText)) return;
    router.post(route(name, alertId), {}, {
        preserveScroll: true,
        onStart: () => (busy.value = alertId),
        onFinish: () => (busy.value = null),
    });
}

function formatTime(value) {
    if (!value) return '';
    return new Date(value).toLocaleString('es-PE', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

function storageUrl(path) {
    if (!path) return '';
    if (path.startsWith('http')) return path;
    return encodeURI('/storage' + (path.startsWith('/') ? path : '/' + path));
}
</script>

<template>
    <AuthenticatedLayout title="Alertas de la IA">
        <PageHeader title="Alertas de la IA" description="Comprobantes por validar, clientes molestos y oportunidades de cierre detectadas por la IA.">
            <UiBadge :tone="pendingCount ? 'danger' : 'success'" dot>{{ pendingCount }} pendientes</UiBadge>
        </PageHeader>

        <UiTabs v-model="filter" :options="filters" class="mb-4" />

        <UiCard v-if="!visible.length">
            <UiEmpty :icon="PartyPopper" title="Todo en orden" description="No hay alertas ni pagos por verificar en este momento." />
        </UiCard>

        <div class="space-y-3">
            <UiCard v-for="alert in visible" :key="alert.id" :padded="false" :class="['border-l-4', kindOf(alert).bar, alert.is_resolved && 'opacity-60']">
                <div class="space-y-3 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <UiBadge :tone="kindOf(alert).tone" :icon="kindOf(alert).icon">{{ kindOf(alert).label }}</UiBadge>
                            <span class="inline-flex items-center gap-1 text-xs text-fg-subtle"><Clock class="h-3 w-3" />{{ formatTime(alert.created_at) }}</span>
                            <UiBadge v-if="alert.is_resolved" size="xs" :icon="CheckCheck">Atendida</UiBadge>
                        </div>
                        <UiButton size="sm" :icon="MessageSquare" :href="route('chat.show', alert.conversation_id)">Ir al chat</UiButton>
                    </div>

                    <blockquote class="rounded-lg border-l-2 border-line-strong bg-subtle px-3 py-2 text-sm text-fg">“{{ alert.key_message }}”</blockquote>

                    <div class="flex gap-2 text-sm">
                        <Brain class="mt-0.5 h-4 w-4 shrink-0 text-accent" />
                        <p class="text-fg-muted">{{ alert.ai_context }}</p>
                    </div>

                    <div v-if="alert.order?.payment_proof_photo" class="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-[auto,1fr]">
                        <a :href="storageUrl(alert.order.payment_proof_photo)" target="_blank" rel="noopener" class="block w-full max-w-[200px]">
                            <img :src="storageUrl(alert.order.payment_proof_photo)" alt="Comprobante de pago" loading="lazy" class="max-h-48 w-full rounded-md border border-line bg-white object-contain p-1" />
                        </a>
                        <dl class="space-y-1.5 self-center text-sm">
                            <div class="flex justify-between gap-3 border-b border-line pb-1.5"><dt class="text-fg-subtle">Total del pedido</dt><dd class="font-medium tabular-nums text-fg">{{ money(alert.order.total) }}</dd></div>
                            <div class="flex justify-between gap-3 border-b border-line pb-1.5"><dt class="text-fg-subtle">Fecha</dt><dd class="text-fg">{{ new Date(alert.order.created_at).toLocaleDateString('es-PE') }}</dd></div>
                            <div class="flex justify-between gap-3"><dt class="text-fg-subtle">Método</dt><dd class="text-fg">{{ alert.order.payment_method ? alert.order.payment_method.title : 'Yape / Plin' }}</dd></div>
                        </dl>
                    </div>

                    <div v-if="alert.order?.payment_method?.type === 'efectivo'" class="flex items-center gap-2 rounded-lg bg-success-soft px-3 py-2 text-sm text-fg">
                        <Banknote class="h-4 w-4 text-success" /> Efectivo contra entrega · cobrar <strong class="tabular-nums">{{ money(alert.order.total) }}</strong>
                    </div>
                </div>

                <div v-if="!alert.is_resolved" class="flex flex-wrap items-center justify-end gap-2 border-t border-line bg-subtle/40 px-4 py-3">
                    <UiButton v-if="alert.order" size="sm" variant="ghost" :icon="ClipboardList" @click="openOrderModal(alert.order)">Ver pedido</UiButton>
                    <template v-if="alert.type === 'pago_revision'">
                        <UiButton
                            v-if="alert.order?.payment_method?.type !== 'efectivo'"
                            size="sm"
                            variant="danger-soft"
                            :icon="XCircle"
                            :loading="busy === alert.id"
                            @click="post('ai-alerts.reject-payment', alert.id, '¿Rechazar el comprobante? Se avisará al cliente.')"
                        >Rechazar</UiButton>
                        <UiButton size="sm" variant="primary" :icon="Truck" @click="openAssignModal(alert.order)">Aprobar y enviar a reparto</UiButton>
                    </template>
                    <UiButton v-else size="sm" variant="primary" :icon="CheckCheck" :loading="busy === alert.id" @click="post('ai-alerts.resolve', alert.id)">Marcar como atendida</UiButton>
                </div>
            </UiCard>
        </div>

        <OrderCardModal
            v-if="showOrderModal"
            :is-open="showOrderModal"
            :existing-order="selectedOrder"
            :read-only="true"
            :payment-methods="paymentMethods"
            @close="showOrderModal = false"
        />
        <AssignDeliveryModal v-if="showAssignModal" :order="selectedOrderForAssign" @close="showAssignModal = false" />
    </AuthenticatedLayout>
</template>
