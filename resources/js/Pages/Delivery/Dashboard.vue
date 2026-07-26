<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { ref } from 'vue';
import { useForm, Link } from '@inertiajs/vue3';

const props = defineProps({
    orders: Array,
});

const activeChatOrder = ref(null);
const activeEvidenceOrder = ref(null);

// Formulario para Chat Interno
const messageForm = useForm({
    message: '',
});

// Formulario para Foto Evidencia
const evidenceForm = useForm({
    evidence: null,
});

const sendMessage = (conversationId) => {
    messageForm.post(route('internal.messages.store', conversationId), {
        onSuccess: () => messageForm.reset(),
    });
};

const submitEvidence = (orderId) => {
    evidenceForm.post(route('delivery.complete', orderId), {
        onSuccess: () => {
            activeEvidenceOrder.value = null;
            evidenceForm.reset();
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
        
    <div class="min-h-screen bg-gray-100 p-4 max-w-md mx-auto space-y-4 font-sans pb-20">
        <!-- Encabezado Repartidor -->
        <div class="bg-slate-900 text-white p-4 rounded-2xl shadow-md flex justify-between items-center">
            <div>
                <h1 class="font-bold text-lg flex items-center gap-2">🛵 Repartos del Día</h1>
                <p class="text-xs text-gray-400">{{ orders.length }} Pedidos pendientes</p>
            </div>
            <span class="bg-green-500 text-slate-900 text-[10px] font-extrabold px-2.5 py-1 rounded-full uppercase">
                En Ruta
            </span>
        </div>

        <!-- Sin entregas pendientes -->
        <div v-if="orders.length === 0" class="bg-white p-8 rounded-2xl text-center space-y-2 border">
            <p class="text-3xl">🎉</p>
            <p class="font-bold text-gray-700 text-sm">¡No tienes repartos pendientes!</p>
            <p class="text-xs text-gray-400">Los nuevos pedidos asignados por los asesores aparecerán aquí.</p>
        </div>

        <!-- Tarjetas de Pedidos -->
        <div v-for="order in orders" :key="order.id" class="bg-white rounded-2xl p-4 shadow-sm border space-y-3">
            <div class="flex justify-between items-start border-b pb-2">
                <div>
                    <span class="text-[10px] bg-indigo-100 text-indigo-700 font-bold px-2 py-0.5 rounded uppercase">
                        Orden #{{ order.id }}
                    </span>
                    <h3 class="font-bold text-sm text-gray-800 mt-1">{{ order.client_name }}</h3>
                </div>
                <span class="font-extrabold text-green-600 text-sm">S/ {{ order.total }}</span>
            </div>

            <!-- Detalles del pedido -->
            <div class="text-xs space-y-1.5 bg-gray-50 p-3 rounded-xl border">
                <p><span class="font-bold text-gray-700">📦 Pedido:</span> {{ order.order_details }}</p>
                <p><span class="font-bold text-gray-700">📍 Dirección:</span> {{ order.address }} ({{ order.district }})</p>
                <p v-if="order.reference"><span class="font-bold text-gray-700">🔍 Ref:</span> {{ order.reference }}</p>
                <p><span class="font-bold text-gray-700">📞 Teléfono:</span> <a :href="'tel:' + order.phone" class="text-blue-600 underline font-bold">{{ order.phone }}</a></p>
                <p><span class="font-bold text-gray-700">👤 Asesor Venta:</span> {{ order.seller ? order.seller.name : 'IA' }}</p>
                <p v-if="order.repartidor"><span class="font-bold text-gray-700">🛵 Repartidor:</span> {{ order.repartidor.name }}</p>
                <p><span class="font-bold text-gray-700">📌 Estado:</span> {{ order.status === 'entregado' ? 'Entregado' : order.status === 'en_ruta' ? 'En ruta' : order.status === 'aprobado_delivery' ? 'Aprobado' : order.status }}</p>
            </div>
            <!-- Botones de Acción Rápida -->
            <div class="grid grid-cols-2 gap-2 text-xs">
                <button 
                    @click="openGoogleMaps(order.address, order.district)" 
                    class="bg-blue-50 text-blue-700 font-bold p-2.5 rounded-xl border border-blue-200 flex items-center justify-center gap-1"
                >
                    🗺️ Ver Mapa
                </button>
                <Link
                    v-if="order.internal_conversation_id"
                    :href="route('internal-chat.show', order.internal_conversation_id)"
                    class="bg-indigo-50 text-indigo-700 font-bold p-2.5 rounded-xl border border-indigo-200 flex items-center justify-center gap-1 text-xs"
                >
                    💬 Chat Asesor
                </Link>
            </div>

            <!-- CHAT INTERNO DESPLEGABLE (Asesor <-> Repartidor) -->
            <div v-if="activeChatOrder === order.id" class="bg-indigo-50/50 p-3 rounded-xl border border-indigo-100 space-y-3">
                <p class="text-[10px] font-bold text-indigo-800 uppercase">💬 Chat Interno con Asesor</p>
                <div class="max-h-40 overflow-y-auto space-y-2 text-xs">
                    <div 
                        v-for="msg in order.internal_messages" 
                        :key="msg.id" 
                        :class="msg.sender_id === $page.props.auth.user.id ? 'text-right' : 'text-left'"
                    >
                        <div 
                            :class="msg.sender_id === $page.props.auth.user.id ? 'bg-indigo-600 text-white ml-auto' : 'bg-white text-gray-800 border mr-auto'"
                            class="inline-block p-2 rounded-lg max-w-[85%] text-xs shadow-sm"
                        >
                            <p class="font-semibold text-[9px] opacity-75">{{ msg.sender ? msg.sender.name : 'Usuario' }}</p>
                            <p>{{ msg.message }}</p>
                        </div>
                    </div>
                </div>

                <form @submit.prevent="sendMessage(order.id)" class="flex gap-2">
                    <input 
                        v-model="messageForm.message" 
                        type="text" 
                        placeholder="Escribe una pregunta al asesor..." 
                        class="w-full text-xs border rounded-lg p-2 bg-white"
                        required 
                    />
                    <button type="submit" class="bg-indigo-600 text-white font-bold px-3 py-1.5 rounded-lg text-xs">
                        Enviar
                    </button>
                </form>
            </div>

            <!-- BOTÓN COMPLETAR ENTREGA -->
            <button v-if="$page.props.auth.rol === 'Repartidor'"
                @click="activeEvidenceOrder = activeEvidenceOrder === order.id ? null : order.id"
                class="w-full bg-green-600 hover:bg-green-700 text-white font-bold p-3 rounded-xl text-xs transition shadow-sm flex items-center justify-center gap-1"
            >
                ✅ Marcar como Entregado
            </button>

            <!-- FORMULARIO DE SUBIDA DE EVIDENCIA -->
            <div v-if="activeEvidenceOrder === order.id" class="bg-green-50 p-3 rounded-xl border border-green-200 space-y-3">
                <p class="text-xs font-bold text-green-800">📸 Sube la Foto Evidencia de Entrega:</p>
                <input 
                    type="file" 
                    accept="image/*" 
                    capture="environment" 
                    @change="handleFileUpload" 
                    class="w-full text-xs bg-white p-1.5 rounded border"
                    required 
                />
                <button 
                    @click="submitEvidence(order.id)" 
                    :disabled="evidenceForm.processing"
                    class="w-full bg-green-700 text-white font-bold p-2 rounded-lg text-xs shadow"
                >
                    <span v-if="evidenceForm.processing">Guardando...</span>
                    <span v-else>Confirmar Entrega</span>
                </button>
            </div>
        </div>
    </div>
    </AuthenticatedLayout>
</template>