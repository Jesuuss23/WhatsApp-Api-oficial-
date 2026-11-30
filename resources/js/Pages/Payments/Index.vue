<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useAbilities } from '@/composables/useAbilities';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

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
    review: ['Por validar', 'bg-amber-100 text-amber-800'],
    paid: ['Pagado', 'bg-emerald-100 text-emerald-800'],
    failed: ['Fallido', 'bg-red-100 text-red-700'],
    rejected: ['Rechazado', 'bg-red-100 text-red-700'],
    refunded: ['Reembolsado', 'bg-slate-200 text-slate-700'],
    partially_refunded: ['Reembolso parcial', 'bg-slate-200 text-slate-700'],
};

const money = (n) => 'S/ ' + Number(n || 0).toFixed(2);
const preview = ref(null);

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
    router.post(route('payments.reconcile'), {}, { preserveScroll: true });
}

function copy(url) {
    navigator.clipboard?.writeText(url);
}
</script>

<template>
    <Head title="Pagos" />
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-6xl mx-auto space-y-4 min-h-screen text-xs">
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">💰 Pagos</h1>
                    <p class="text-gray-500 mt-0.5">Cobrado hoy: <b class="text-emerald-700">{{ money(totals.paid_today) }}</b> · Por validar: <b class="text-amber-700">{{ totals.review }}</b></p>
                </div>
                <div class="flex gap-2">
                    <button @click="reconcile" class="border border-gray-200 hover:bg-gray-50 font-bold px-3 py-2 rounded-xl">🔄 Verificar con Culqi</button>
                    <Link v-if="can('payments.manage')" :href="route('settings.culqi.edit')" class="border border-gray-200 hover:bg-gray-50 font-bold px-3 py-2 rounded-xl">⚙️ Pasarela</Link>
                </div>
            </div>

            <div class="flex flex-wrap gap-1.5 font-bold">
                <Link v-for="(label, key) in filters" :key="key" :href="route('payments.index', { status: key })" preserve-scroll
                      :class="['px-3 py-1.5 rounded-xl', status === key ? 'bg-blue-600 text-white' : 'bg-white border border-gray-200 text-gray-700']">{{ label }}</Link>
            </div>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-2xs overflow-x-auto">
                <table class="w-full text-left">
                    <thead class="bg-gray-50 text-gray-500 uppercase tracking-wider">
                        <tr>
                            <th class="p-3">Fecha</th>
                            <th class="p-3">Pedido</th>
                            <th class="p-3">Medio</th>
                            <th class="p-3">Monto</th>
                            <th class="p-3">Estado</th>
                            <th class="p-3 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr v-if="!payments.data.length"><td colspan="6" class="p-6 text-center text-gray-500">No hay pagos.</td></tr>
                        <tr v-for="p in payments.data" :key="p.id" class="align-top">
                            <td class="p-3 text-gray-500 whitespace-nowrap">{{ p.created_at }}</td>
                            <td class="p-3">
                                <p class="font-bold text-gray-900">#{{ p.order_id }} · {{ p.client }}</p>
                                <Link v-if="p.conversation_id" :href="route('chat.show', p.conversation_id)" class="text-blue-600">Abrir chat</Link>
                            </td>
                            <td class="p-3">
                                <p class="font-bold">{{ p.provider === 'culqi' ? 'Culqi' : 'Manual' }} · {{ p.method || p.method_title || '—' }}</p>
                                <p v-if="p.external_id" class="text-gray-400 font-mono">{{ p.external_id }}<span v-if="p.mode === 'test'" class="text-amber-600"> (prueba)</span></p>
                                <button v-if="p.proof_url" @click="preview = p.proof_url" class="text-blue-600 font-bold">Ver comprobante</button>
                            </td>
                            <td class="p-3 font-bold whitespace-nowrap">
                                {{ money(p.amount) }}
                                <p v-if="p.refunded_amount > 0" class="text-gray-500 font-normal">Reembolsado {{ money(p.refunded_amount) }}</p>
                            </td>
                            <td class="p-3">
                                <span :class="['px-2 py-0.5 rounded-md font-bold', (statusLabels[p.status] || [])[1]]">{{ (statusLabels[p.status] || [p.status])[0] }}</span>
                                <p v-if="p.failure_message" class="text-gray-500 mt-1">{{ p.failure_message }}</p>
                                <p v-if="p.reviewer" class="text-gray-400 mt-1">por {{ p.reviewer }}</p>
                            </td>
                            <td class="p-3 text-right whitespace-nowrap space-x-1">
                                <template v-if="p.provider === 'manual' && p.status === 'review'">
                                    <button @click="approve(p)" class="px-2.5 py-1 rounded-lg bg-emerald-600 text-white font-bold">Aprobar</button>
                                    <button @click="reject(p)" class="px-2.5 py-1 rounded-lg bg-red-50 text-red-700 font-bold">Rechazar</button>
                                </template>
                                <button v-if="p.refundable && can('payments.manage')" @click="refund(p)" class="px-2.5 py-1 rounded-lg bg-slate-100 font-bold">Reembolsar</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="payments.last_page > 1" class="flex justify-center gap-1">
                <template v-for="link in payments.links" :key="link.label">
                    <Link v-if="link.url" :href="link.url" preserve-scroll v-html="link.label"
                          :class="['px-3 py-1.5 rounded-lg', link.active ? 'bg-blue-600 text-white' : 'bg-white border border-gray-200']" />
                </template>
            </div>

            <div v-if="pendingLinks.length" class="bg-white rounded-2xl border border-gray-100 shadow-2xs p-5">
                <p class="font-bold text-gray-900 mb-3">Links de pago vigentes sin pagar</p>
                <ul class="divide-y divide-gray-100">
                    <li v-for="l in pendingLinks" :key="l.id" class="py-2 flex items-center justify-between gap-3">
                        <span><b>#{{ l.order_id }}</b> · {{ l.client }} · {{ money(l.amount) }} · vence {{ l.expires_at }}</span>
                        <button @click="copy(l.url)" class="text-blue-600 font-bold shrink-0">Copiar link</button>
                    </li>
                </ul>
            </div>

            <div v-if="preview" @click="preview = null" class="fixed inset-0 bg-black/70 flex items-center justify-center p-4 z-50">
                <img :src="preview" class="max-h-[90vh] max-w-full rounded-xl" />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
