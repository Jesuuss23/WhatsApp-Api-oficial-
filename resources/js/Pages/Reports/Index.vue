<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
defineProps({
    metrics: Object
});
</script>

<template>
    <AuthenticatedLayout>
    <div class="p-6 max-w-6xl mx-auto space-y-6 font-sans">
        <!-- Encabezado -->
        <div class="border-b pb-4">
            <h1 class="text-2xl font-bold text-gray-800 flex items-center gap-2">
                📈 Reportes de Atribución y Métricas
            </h1>
            <p class="text-xs text-gray-500">Métricas completas de ventas por Asesor, efectividad de la IA y Logística.</p>
        </div>

        <!-- Tarjetas Principales -->
        <div class="grid grid-cols-2 gap-4">
            <div class="bg-gradient-to-r from-green-600 to-emerald-700 text-white p-5 rounded-2xl shadow-sm">
                <p class="text-xs font-semibold opacity-80 uppercase tracking-wider">Ventas Totales Entregadas</p>
                <h2 class="text-3xl font-extrabold mt-1">S/ {{ parseFloat(metrics.totalSales || 0).toFixed(2) }}</h2>
                <p class="text-xs mt-2 opacity-90">{{ metrics.totalOrders }} Pedidos completados con éxito</p>
            </div>

            <div class="bg-slate-900 text-white p-5 rounded-2xl shadow-sm flex justify-around items-center">
                <div v-for="seller in metrics.salesBySeller" :key="seller.seller_type" class="text-center">
                    <span class="text-[10px] uppercase font-bold px-2 py-0.5 rounded" :class="seller.seller_type === 'ia' ? 'bg-indigo-500 text-white' : 'bg-green-500 text-white'">
                        Ventas {{ seller.seller_type.toUpperCase() }}
                    </span>
                    <h3 class="text-xl font-extrabold mt-1">S/ {{ parseFloat(seller.total_amount).toFixed(2) }}</h3>
                    <p class="text-[11px] text-gray-400">{{ seller.total_orders }} Pedidos</p>
                </div>
            </div>
        </div>

        <!-- Tablas de Rendimiento -->
        <div class="grid grid-cols-2 gap-6">
            <!-- Ranking Asesores Humanos -->
            <div class="bg-white p-5 rounded-2xl border shadow-sm space-y-3">
                <h3 class="font-bold text-sm text-gray-800 flex items-center gap-2">
                    🏆 Ranking de Vendedores Humanos
                </h3>
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr class="border-b text-gray-400">
                            <th class="pb-2">Asesor</th>
                            <th class="pb-2">Órdenes</th>
                            <th class="pb-2 text-right">Total Vendido</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in metrics.humanSales" :key="item.user_id" class="border-b">
                            <td class="py-2.5 font-bold text-gray-700">{{ item.seller ? item.seller.name : 'Asesor' }}</td>
                            <td class="py-2.5 text-gray-500">{{ item.total_orders }} vtas</td>
                            <td class="py-2.5 text-right font-extrabold text-green-600">S/ {{ parseFloat(item.total_amount).toFixed(2) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Rendimiento de Repartidores -->
            <div class="bg-white p-5 rounded-2xl border shadow-sm space-y-3">
                <h3 class="font-bold text-sm text-gray-800 flex items-center gap-2">
                    🛵 Efectividad de Repartidores
                </h3>
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr class="border-b text-gray-400">
                            <th class="pb-2">Motorizado</th>
                            <th class="pb-2 text-right">Entregas Completadas</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="rep in metrics.deliveryPerformance" :key="rep.repartidor_id" class="border-b">
                            <td class="py-2.5 font-bold text-gray-700">{{ rep.repartidor ? rep.repartidor.name : 'Repartidor' }}</td>
                            <td class="py-2.5 text-right font-bold text-indigo-600">{{ rep.total_delivered }} entregas</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</AuthenticatedLayout>
</template>