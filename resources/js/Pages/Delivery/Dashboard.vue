<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { ref, reactive } from 'vue';
import { useForm, Link } from '@inertiajs/vue3';

const props = defineProps({
    orders: Array,
    repartidores: Array,
    selectedRepartidorId: Number,
});

const activeEvidenceOrder = ref(null);
const evidenceForm = useForm({
    evidence: null,
    cashReceived: false,
});

const submitEvidence = (orderId) => {
    const data = new FormData();
    data.append('evidence', evidenceForm.evidence);
    if (evidenceForm.cashReceived) data.append('cash_received', '1');
    
    fetch(route('delivery.complete', orderId), {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content },
        body: data,
    }).then(res => {
        if (res.ok) {
            activeEvidenceOrder.value = null;
            window.location.reload();
        }
    });
};

const handleFileUpload = (e) => {
    evidenceForm.evidence = e.target.files[0];
};

const openGoogleMaps = (address, district) => {
    if (/^https?:\/\//i.test(address)) {
        window.open(address, '_blank');
        return;
    }
    const cleanAddress = address.replace(/https?:\/\/\S+/g, '').trim();
    const query = encodeURIComponent(`${cleanAddress}, ${district}, Lima, Perú`);
    window.open(`https://www.google.com/maps/search/?api=1&query=${query}`, '_blank');
};
</script>

<template>
    <AuthenticatedLayout>
        <div class="p-6 max-w-5xl mx-auto space-y-6 font-sans">
            <!-- Encabezado -->
            <div class="flex justify-between items-center border-b pb-4">
                <div>
                    <h1 class="text-2xl font-bold text-gray-800 flex items-center gap-2">🛵 Repartos</h1>
                    <p class="text-xs text-gray-500">Monitoreo de entregas y repartidores.</p>
                </div>
                <span class="bg-green-500 text-white text-xs font-extrabold px-3 py-1 rounded-full">
                    {{ orders.length }} Pedidos
                </span>
            </div>

            <!-- Lista de repartidores (solo asesor/admin) -->
            <div v-if="repartidores.length > 0" class="bg-white rounded-xl shadow-sm border p-4">
                <h2 class="font-semibold text-sm mb-3">Repartidores</h2>
                <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                    <Link
                        v-for="rep in repartidores"
                        :key="rep.id"
                        :href="route('delivery.index', { repartidor_id: rep.id })"
                        class="flex items-center justify-between p-3 rounded-xl border hover:bg-gray-50 transition cursor-pointer text-xs"
                        :class="{ 'ring-2 ring-blue-500': selectedRepartidorId === rep.id }"
                    >
                        <span class="font-medium">{{ rep.name }}</span>
                        <span class="bg-red-100 text-red-700 font-bold px-2 py-0.5 rounded-full">{{ rep.pending_count }}</span>
                    </Link>
                </div>
            </div>

            <!-- Órdenes (del repartidor seleccionado o propias si es repartidor) -->
            <div v-if="orders.length > 0" class="space-y-4">
                <div v-for="order in orders" :key="order.id" class="bg-white rounded-2xl p-4 shadow-sm border space-y-3">
                    <!-- Cabecera de la orden -->
                    <div class="flex justify-between items-start border-b pb-2">
                        <div>
                            <span class="text-[10px] bg-indigo-100 text-indigo-700 font-bold px-2 py-0.5 rounded uppercase">
                                Orden #{{ order.id }}
                            </span>
                            <h3 class="font-bold text-sm text-gray-800 mt-1">{{ order.client_name }}</h3>
                        </div>
                        <span class="font-extrabold text-green-600 text-sm">S/ {{ order.total }}</span>
                    </div>

                    <!-- Detalles -->
                    <div class="text-xs space-y-1.5 bg-gray-50 p-3 rounded-xl border">
                        <p><span class="font-bold text-gray-700">📦 Pedido:</span> {{ order.order_details }}</p>
                        <p><span class="font-bold text-gray-700">📍 Dirección:</span> {{ order.address }} ({{ order.district }})</p>
                        <p v-if="order.reference"><span class="font-bold text-gray-700">🔍 Ref:</span> {{ order.reference }}</p>
                        <p><span class="font-bold text-gray-700">📞 Teléfono:</span> <a :href="'tel:' + order.phone" class="text-blue-600 underline font-bold">{{ order.phone }}</a></p>
                        <p><span class="font-bold text-gray-700">👤 Asesor Venta:</span> {{ order.seller ? order.seller.name : 'IA' }}</p>
                        <p v-if="order.repartidor"><span class="font-bold text-gray-700">🛵 Repartidor:</span> {{ order.repartidor.name }}</p>
                        <p><span class="font-bold text-gray-700">📌 Estado:</span> {{ order.status === 'entregado' ? 'Entregado' : order.status === 'en_ruta' ? 'En ruta' : order.status === 'aprobado_delivery' ? 'Aprobado' : order.status }}</p>
                        <p>
                            <span class="font-bold text-gray-700">💳 Pago:</span>
                            {{ order.payment_method?.type === 'efectivo' ? 'Efectivo (cobrar en entrega)' : (order.payment_method?.title || 'No especificado') }}
                        </p>
                    </div>

                    <!-- Botones de acción (solo para repartidores) -->
                    <template v-if="$page.props.auth.rol === 'Repartidor'">
                        <div class="grid grid-cols-2 gap-2 text-xs">
                            <button @click="openGoogleMaps(order.address, order.district)" 
                                    class="bg-blue-50 text-blue-700 font-bold p-2.5 rounded-xl border border-blue-200 flex items-center justify-center gap-1">
                                🗺️ Ver Mapa
                            </button>
                            <Link
                                v-if="order.internal_conversation_id"
                                :href="route('internal-chat.show', order.internal_conversation_id)"
                                class="bg-indigo-50 text-indigo-700 font-bold p-2.5 rounded-xl border border-indigo-200 flex items-center justify-center gap-1"
                            >
                                💬 Chat Asesor
                            </Link>
                        </div>

                        <!-- Marcar como entregado -->
                        <button @click="activeEvidenceOrder = activeEvidenceOrder === order.id ? null : order.id"
                                class="w-full bg-green-600 hover:bg-green-700 text-white font-bold p-3 rounded-xl text-xs transition shadow-sm flex items-center justify-center gap-1">
                            ✅ Marcar como Entregado
                        </button>

                        <!-- Formulario de evidencia -->
                        <div v-if="activeEvidenceOrder === order.id" class="bg-green-50 p-3 rounded-xl border border-green-200 space-y-3">
                            <p class="text-xs font-bold text-green-800">📸 Sube la Foto Evidencia de Entrega:</p>
                            <input type="file" accept="image/*" capture="environment" @change="handleFileUpload" 
                                   class="w-full text-xs bg-white p-1.5 rounded border" required />
                            <label v-if="order.payment_method?.type === 'efectivo'" class="flex items-center gap-2 text-xs">
                                <input type="checkbox" v-model="evidenceForm.cashReceived" class="rounded" />
                                💵 Confirmo que recibí el pago en efectivo
                            </label>
                            <button @click="submitEvidence(order.id)" :disabled="evidenceForm.processing"
                                    class="w-full bg-green-700 text-white font-bold p-2 rounded-lg text-xs shadow">
                                Confirmar Entrega
                            </button>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Mensaje si no hay órdenes -->
            <div v-if="orders.length === 0 && !repartidores.length" class="bg-white p-8 rounded-2xl text-center space-y-2 border">
                <p class="text-3xl">🎉</p>
                <p class="font-bold text-gray-700 text-sm">No tienes repartos pendientes.</p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>