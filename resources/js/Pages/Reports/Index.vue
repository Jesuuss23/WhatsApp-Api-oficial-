<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';

defineProps({ metrics: Object });

// Modal Asesor
const showSellerModal = ref(false);
const sellerOrders = ref([]);
const selectedSeller = ref(null);

async function viewSellerOrders(userId) {
    try {
        const res = await fetch(route('api.reports.ordersBySeller', { user: userId }));
        sellerOrders.value = await res.json();
        selectedSeller.value = userId;
        showSellerModal.value = true;
    } catch (e) {
        console.error(e);
    }
}

// Modal Repartidor
const showRepartidorModal = ref(false);
const repartidorOrders = ref([]);
const selectedRepartidor = ref(null);

async function viewRepartidorOrders(userId) {
    try {
        const res = await fetch(route('api.reports.ordersByRepartidor', { user: userId }));
        repartidorOrders.value = await res.json();
        selectedRepartidor.value = userId;
        showRepartidorModal.value = true;
    } catch (e) {
        console.error(e);
    }
}
</script>

<template>
    <AuthenticatedLayout>
    <div class="p-6 max-w-6xl mx-auto space-y-6 font-sans">
        <!-- Encabezado -->
        <div class="border-b pb-4">
            <h1 class="text-2xl font-bold text-gray-800 flex items-center gap-2">📈 Reportes de Atribución y Métricas</h1>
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
                    <span class="text-[10px] uppercase font-bold px-2 py-0.5 rounded"
                          :class="seller.seller_type === 'ia' ? 'bg-indigo-500 text-white' : 'bg-green-500 text-white'">
                        Ventas {{ seller.seller_type === 'ia' ? 'IA' : 'Humanas' }}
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
                <h3 class="font-bold text-sm text-gray-800 flex items-center gap-2">🏆 Ranking de Vendedores Humanos</h3>
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr class="border-b text-gray-400">
                            <th class="pb-2">Asesor</th>
                            <th class="pb-2">Órdenes</th>
                            <th class="pb-2 text-right">Total Vendido</th>
                            <th class="pb-2 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in metrics.humanSales" :key="item.user_id" class="border-b">
                            <td class="py-2.5 font-bold text-gray-700">{{ item.seller ? item.seller.name : 'Asesor' }}</td>
                            <td class="py-2.5 text-gray-500">{{ item.total_orders }} vtas</td>
                            <td class="py-2.5 text-right font-extrabold text-green-600">S/ {{ parseFloat(item.total_amount).toFixed(2) }}</td>
                            <td class="py-2.5 text-right">
                                <button @click="viewSellerOrders(item.user_id)" class="text-blue-600 hover:underline">Ver pedidos</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Rendimiento de Repartidores -->
            <div class="bg-white p-5 rounded-2xl border shadow-sm space-y-3">
                <h3 class="font-bold text-sm text-gray-800 flex items-center gap-2">🛵 Efectividad de Repartidores</h3>
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr class="border-b text-gray-400">
                            <th class="pb-2">Motorizado</th>
                            <th class="pb-2 text-right">Entregas Hoy</th>
                            <th class="pb-2 text-right">Pendientes</th>
                            <th class="pb-2 text-right">Total Entregas</th>
                            <th class="pb-2 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="rep in metrics.deliveryPerformance" :key="rep.repartidor_id" class="border-b">
                            <td class="py-2.5 font-bold text-gray-700">{{ rep.repartidor ? rep.repartidor.name : 'Repartidor' }}</td>
                            <td class="py-2.5 text-right text-green-600">{{ rep.delivered_today || 0 }}</td>
                            <td class="py-2.5 text-right text-orange-600">{{ rep.pending || 0 }}</td>
                            <td class="py-2.5 text-right font-bold text-indigo-600">{{ rep.total_delivered }}</td>
                            <td class="py-2.5 text-right">
                                <button @click="viewRepartidorOrders(rep.repartidor_id)" class="text-blue-600 hover:underline">Ver detalle</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Modal Asesor -->
        <div v-if="showSellerModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
            <div class="bg-white rounded-lg max-w-2xl w-full p-6 max-h-[80vh] overflow-auto space-y-4">
                <div class="flex justify-between items-center">
                    <h3 class="text-lg font-bold">Pedidos del Asesor</h3>
                    <button @click="showSellerModal = false" class="text-gray-500 hover:text-gray-700 text-xl">&times;</button>
                </div>
                <table class="w-full text-xs">
                    <thead>
                        <tr class="border-b text-gray-500">
                            <th class="pb-2 text-left">ID</th>
                            <th class="pb-2 text-left">Cliente</th>
                            <th class="pb-2 text-right">Total</th>
                            <th class="pb-2 text-right">Fecha</th>
                            <th class="pb-2 text-right">Chat</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="order in sellerOrders" :key="order.id" class="border-b">
                            <td class="py-1.5">#{{ order.id }}</td>
                            <td class="py-1.5">{{ order.client_name }}</td>
                            <td class="py-1.5 text-right">S/ {{ order.total }}</td>
                            <td class="py-1.5 text-right">{{ order.created_at }}</td>
                            <td class="py-1.5 text-right">
                                <Link v-if="order.conversation_id" :href="route('chat.show', order.conversation_id)" class="text-blue-600 hover:underline">Ir al chat</Link>
<span v-else class="text-gray-400">Sin chat</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Modal Repartidor -->
        <div v-if="showRepartidorModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
            <div class="bg-white rounded-lg max-w-2xl w-full p-6 max-h-[80vh] overflow-auto space-y-4">
                <div class="flex justify-between items-center">
                    <h3 class="text-lg font-bold">Pedidos del Repartidor</h3>
                    <button @click="showRepartidorModal = false" class="text-gray-500 hover:text-gray-700 text-xl">&times;</button>
                </div>
                <table class="w-full text-xs">
                    <thead>
                        <tr class="border-b text-gray-500">
                            <th class="pb-2 text-left">ID</th>
                            <th class="pb-2 text-left">Cliente</th>
                            <th class="pb-2 text-right">Total</th>
                            <th class="pb-2 text-right">Estado</th>
                            <th class="pb-2 text-right">Fecha</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="repartidorOrders.length === 0">
                            <td colspan="5" class="py-4 text-center text-gray-500">No hay pedidos registrados para este repartidor.</td>
                        </tr>
                        <tr v-for="order in repartidorOrders" :key="order.id" class="border-b">
                            <td class="py-1.5">#{{ order.id }}</td>
                            <td class="py-1.5">{{ order.client_name }}</td>
                            <td class="py-1.5 text-right">S/ {{ order.total }}</td>
                            <td class="py-1.5 text-right capitalize">{{ order.status }}</td>
                            <td class="py-1.5 text-right">{{ order.created_at }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    </AuthenticatedLayout>
</template>