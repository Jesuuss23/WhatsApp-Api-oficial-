<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Printer } from 'lucide-vue-next';
import { money } from '@/lib/format';

const props = defineProps({
    run: Object,
    orders: Array,
    totals: Object,
    generatedAt: String,
});

const dayLabel = computed(() =>
    new Date(props.run.date + 'T12:00:00').toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }),
);

const STATUS = {
    entregado: 'Entregado',
    no_entregado: 'No entregado',
    cancelado: 'Devuelto',
    en_ruta: 'En ruta',
    aprobado_delivery: 'Por salir',
};
const statusLabel = (s) => STATUS[s] ?? s;

const diffLabel = computed(() => {
    const d = props.totals.difference;
    if (Math.abs(d) < 0.01) return 'Cuadra';
    return d > 0 ? `Sobran ${money(d)}` : `Faltan ${money(-d)}`;
});

function print() {
    window.print();
}
</script>

<template>
    <Head :title="`Hoja de ruta · ${run.name}`" />

    <div class="manifest mx-auto max-w-5xl bg-white p-6 text-sm text-gray-900">
        <div class="no-print mb-4 flex items-center justify-between gap-2">
            <Link :href="route('delivery.dispatch', { date: run.date })" class="inline-flex items-center gap-1.5 text-gray-600 hover:text-gray-900">
                <ArrowLeft class="h-4 w-4" aria-hidden="true" /> Volver al despacho
            </Link>
            <button type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3 py-1.5 font-medium text-white hover:bg-gray-700" @click="print">
                <Printer class="h-4 w-4" aria-hidden="true" /> Imprimir
            </button>
        </div>

        <header class="mb-4 flex flex-wrap items-end justify-between gap-2 border-b border-gray-300 pb-3">
            <div>
                <h1 class="text-xl font-bold">Hoja de ruta · {{ run.name }}</h1>
                <p class="first-letter:uppercase">{{ dayLabel }} · salida {{ run.departure_time }}</p>
            </div>
            <div class="text-right">
                <p><span class="text-gray-500">Repartidor:</span> <strong>{{ run.courier || 'Sin asignar' }}</strong></p>
                <p class="text-xs text-gray-500">Impreso {{ generatedAt }}</p>
            </div>
        </header>

        <table class="w-full border-collapse">
            <thead>
                <tr class="border-b border-gray-400 text-left text-xs uppercase text-gray-500">
                    <th class="py-1.5 pr-2">#</th>
                    <th class="py-1.5 pr-2">Cliente y dirección</th>
                    <th class="py-1.5 pr-2">Pedido</th>
                    <th class="py-1.5 pr-2">Franja</th>
                    <th class="py-1.5 pr-2 text-right">Cobrar</th>
                    <th class="py-1.5 pr-2 text-right">Cobrado</th>
                    <th class="py-1.5">Estado / firma</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="o in orders" :key="o.id" class="break-inside-avoid border-b border-gray-200 align-top">
                    <td class="py-2 pr-2 font-bold">{{ o.position }}</td>
                    <td class="py-2 pr-2">
                        <p class="font-semibold">{{ o.client_name }} <span class="font-normal text-gray-500">· #{{ o.id }}</span></p>
                        <p>{{ o.phone }}</p>
                        <p>{{ o.address }}<span v-if="o.district">, {{ o.district }}</span></p>
                        <p v-if="o.reference" class="text-gray-600">Ref.: {{ o.reference }}</p>
                        <p v-if="!o.precise" class="text-xs text-amber-700">Ubicación aproximada</p>
                    </td>
                    <td class="max-w-[16rem] py-2 pr-2 whitespace-pre-line">{{ o.details }}</td>
                    <td class="py-2 pr-2 whitespace-nowrap">{{ o.window || '—' }}</td>
                    <td class="py-2 pr-2 text-right tabular-nums whitespace-nowrap">
                        <span v-if="o.to_collect">{{ money(o.to_collect) }}</span>
                        <span v-else class="text-gray-500">Pagado</span>
                        <p v-if="o.payment" class="text-xs text-gray-500">{{ o.payment }}</p>
                    </td>
                    <td class="py-2 pr-2 text-right tabular-nums whitespace-nowrap">{{ o.collected !== null ? money(o.collected) : '' }}</td>
                    <td class="min-w-[8rem] py-2">
                        <p v-if="['entregado', 'no_entregado', 'cancelado'].includes(o.status)" class="font-medium">{{ statusLabel(o.status) }}</p>
                        <p v-if="o.failure_reason" class="text-xs text-gray-600">{{ o.failure_reason }}</p>
                        <div v-if="!['entregado', 'no_entregado', 'cancelado'].includes(o.status)" class="mt-6 border-b border-gray-400" aria-hidden="true" />
                    </td>
                </tr>
            </tbody>
        </table>

        <section class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-lg border border-gray-300 p-3">
                <p class="text-xs text-gray-500">Pedidos</p>
                <p class="text-lg font-bold">{{ totals.orders }}</p>
                <p class="text-xs text-gray-500">{{ totals.delivered }} entregados · {{ totals.failed }} sin entregar</p>
            </div>
            <div class="rounded-lg border border-gray-300 p-3">
                <p class="text-xs text-gray-500">Por cobrar</p>
                <p class="text-lg font-bold tabular-nums">{{ money(totals.to_collect) }}</p>
            </div>
            <div class="rounded-lg border border-gray-300 p-3">
                <p class="text-xs text-gray-500">Cobrado</p>
                <p class="text-lg font-bold tabular-nums">{{ money(totals.collected) }}</p>
            </div>
            <div class="rounded-lg border border-gray-300 p-3">
                <p class="text-xs text-gray-500">Diferencia (entregados)</p>
                <p class="text-lg font-bold tabular-nums" :class="Math.abs(totals.difference) < 0.01 ? '' : 'text-red-700'">{{ diffLabel }}</p>
            </div>
        </section>

        <footer class="mt-10 grid grid-cols-2 gap-10 text-center text-xs text-gray-500">
            <div class="border-t border-gray-400 pt-1">Firma del repartidor</div>
            <div class="border-t border-gray-400 pt-1">Recibido en base</div>
        </footer>
    </div>
</template>

<style scoped>
@media print {
    .no-print {
        display: none !important;
    }
    .manifest {
        max-width: none;
        padding: 0;
    }
}
@page {
    margin: 12mm;
}
</style>
