<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useAbilities } from '@/composables/useAbilities';
import { Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Copy, CreditCard, FileImage, MessageSquare, RefreshCw, Settings2, Wallet } from 'lucide-vue-next';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiModal, UiPagination, UiStat, UiTable } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    payments: Object,
    pendingLinks: Array,
    status: String,
    totals: Object,
});

const { can } = useAbilities();

const filters = {
    all: 'Todos',
    review: 'Por validar',
    paid: 'Pagados',
    failed: 'Fallidos',
    rejected: 'Rechazados',
    refunded: 'Reembolsados',
};

const statusLabels = {
    review: ['Por validar', 'warning'],
    paid: ['Pagado', 'success'],
    failed: ['Fallido', 'danger'],
    rejected: ['Rechazado', 'danger'],
    refunded: ['Reembolsado', 'neutral'],
    partially_refunded: ['Reembolso parcial', 'neutral'],
};
const statusOf = (s) => statusLabels[s] || [s, 'neutral'];

const preview = ref(null);
const copied = ref(null);
const reconciling = ref(false);

function approve(p) {
    if (confirm(`¿Aprobar el pago de ${money(p.amount)} del pedido #${p.order_id}? Se avisará al cliente.`)) {
        router.post(route('payments.approve', p.id), {}, { preserveScroll: true });
    }
}

function reject(p) {
    const reason = prompt('Motivo del rechazo (opcional):');
    if (reason === null) return;
    router.post(route('payments.reject', p.id), { reason }, { preserveScroll: true });
}

function refund(p) {
    const max = (p.amount - p.refunded_amount).toFixed(2);
    const value = prompt(`Monto a reembolsar (máximo S/ ${max}):`, max);
    if (value === null) return;
    router.post(route('payments.refund', p.id), { amount: value }, { preserveScroll: true });
}

function reconcile() {
    router.post(route('payments.reconcile'), {}, { preserveScroll: true, onStart: () => (reconciling.value = true), onFinish: () => (reconciling.value = false) });
}

function copy(link) {
    navigator.clipboard?.writeText(link.url);
    copied.value = link.id;
    setTimeout(() => (copied.value = null), 1500);
}
</script>

<template>
    <AuthenticatedLayout title="Pagos">
        <PageHeader title="Pagos" description="Valida comprobantes, revisa cobros con tarjeta y gestiona reembolsos.">
            <UiButton :icon="RefreshCw" :loading="reconciling" @click="reconcile">Verificar con Culqi</UiButton>
            <UiButton v-if="can('payments.manage')" :icon="Settings2" :href="route('settings.culqi.edit')">Pasarela</UiButton>
        </PageHeader>

        <div class="mb-4 grid gap-3 sm:grid-cols-2">
            <UiStat label="Cobrado hoy" :value="money(totals.paid_today)" :icon="Wallet" tone="success" />
            <UiStat label="Por validar" :value="totals.review" :icon="FileImage" tone="warning" :href="route('payments.index', { status: 'review' })" />
        </div>

        <div class="mb-3 flex gap-1 overflow-x-auto scrollbar-none">
            <Link
                v-for="(label, key) in filters"
                :key="key"
                :href="route('payments.index', { status: key })"
                preserve-scroll
                :class="['whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium', status === key ? 'bg-primary text-primary-fg' : 'text-fg-muted hover:bg-subtle']"
            >{{ label }}</Link>
        </div>

        <UiCard :padded="false">
            <UiEmpty v-if="!payments.data.length" :icon="CreditCard" title="No hay pagos en este filtro" />
            <UiTable v-else min-width="820px">
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Pedido</th>
                        <th>Medio</th>
                        <th class="text-right">Monto</th>
                        <th>Estado</th>
                        <th class="text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in payments.data" :key="p.id" class="align-top">
                        <td class="whitespace-nowrap text-fg-subtle">{{ p.created_at }}</td>
                        <td>
                            <p class="font-medium text-fg">#{{ p.order_id }} · {{ p.client }}</p>
                            <Link v-if="p.conversation_id" :href="route('chat.show', p.conversation_id)" class="ui-link inline-flex items-center gap-1 text-xs"><MessageSquare class="h-3 w-3" /> Abrir chat</Link>
                        </td>
                        <td>
                            <p class="text-fg">{{ p.provider === 'culqi' ? 'Culqi' : 'Manual' }} · {{ p.method || p.method_title || '—' }}</p>
                            <p v-if="p.external_id" class="font-mono text-xs text-fg-subtle">{{ p.external_id }}<UiBadge v-if="p.mode === 'test'" tone="warning" size="xs" class="ml-1">prueba</UiBadge></p>
                            <button v-if="p.proof_url" type="button" class="ui-link text-xs" @click="preview = p.proof_url">Ver comprobante</button>
                        </td>
                        <td class="whitespace-nowrap text-right font-medium tabular-nums text-fg">
                            {{ money(p.amount) }}
                            <p v-if="p.refunded_amount > 0" class="text-xs font-normal text-fg-subtle">Reembolsado {{ money(p.refunded_amount) }}</p>
                        </td>
                        <td>
                            <UiBadge :tone="statusOf(p.status)[1]" dot>{{ statusOf(p.status)[0] }}</UiBadge>
                            <p v-if="p.failure_message" class="mt-1 text-xs text-fg-muted">{{ p.failure_message }}</p>
                            <p v-if="p.reviewer" class="mt-1 text-xs text-fg-subtle">por {{ p.reviewer }}</p>
                        </td>
                        <td class="whitespace-nowrap text-right">
                            <div class="inline-flex gap-1">
                                <template v-if="p.provider === 'manual' && p.status === 'review'">
                                    <UiButton size="xs" variant="primary" @click="approve(p)">Aprobar</UiButton>
                                    <UiButton size="xs" variant="danger-soft" @click="reject(p)">Rechazar</UiButton>
                                </template>
                                <UiButton v-if="p.refundable && can('payments.manage')" size="xs" @click="refund(p)">Reembolsar</UiButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </UiTable>
        </UiCard>
        <UiPagination :links="payments.links" />

        <UiCard v-if="pendingLinks.length" title="Links de pago vigentes sin pagar" class="mt-4" flush>
            <ul class="divide-y divide-line">
                <li v-for="l in pendingLinks" :key="l.id" class="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                    <span class="min-w-0 text-fg"><strong>#{{ l.order_id }}</strong> · {{ l.client }} · <span class="tabular-nums">{{ money(l.amount) }}</span> <span class="text-fg-subtle">· vence {{ l.expires_at }}</span></span>
                    <UiButton size="xs" variant="ghost" :icon="Copy" @click="copy(l)">{{ copied === l.id ? 'Copiado' : 'Copiar link' }}</UiButton>
                </li>
            </ul>
        </UiCard>

        <UiModal :show="!!preview" title="Comprobante" size="lg" @close="preview = null">
            <img :src="preview" alt="Comprobante de pago" class="mx-auto max-h-[75vh] rounded-lg" />
        </UiModal>
    </AuthenticatedLayout>
</template>
