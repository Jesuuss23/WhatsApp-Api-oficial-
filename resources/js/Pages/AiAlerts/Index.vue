<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import OrderCardModal from '@/Components/OrderCardModal.vue';
import AssignDeliveryModal from '@/Components/AssignDeliveryModal.vue';
const showAssignModal = ref(false);
const selectedOrderForAssign = ref(null);

const openAssignModal = (order) => {
    selectedOrderForAssign.value = order;
    showAssignModal.value = true;
};
const props = defineProps({
    alerts: Array,
    paymentMethods: Array, // se pasa desde el controlador
});

const form = useForm({});

const showOrderModal = ref(false);
const selectedOrder = ref(null);

const openOrderModal = (order) => {
    console.log('Orden recibida:', order);
    selectedOrder.value = order;
    showOrderModal.value = true;
};

const approvePayment = (alertId) => {
    form.post(route('ai-alerts.approve-payment', alertId));
};

const rejectPayment = (alertId) => {
    form.post(route('ai-alerts.reject-payment', alertId));
};

const resolveAlert = (alertId) => {
    form.post(route('ai-alerts.resolve', alertId));
};

const formatTime = (dateString) => {
    if (!dateString) return '';
    const date = new Date(dateString);
    return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
};
</script>

<template>
    <AuthenticatedLayout>
    <div class="p-6 max-w-5xl mx-auto space-y-6">
        <!-- Encabezado -->
        <div class="flex justify-between items-center border-b pb-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-800 flex items-center gap-2">
                    🚨 Centro de Alertas e Insights de IA
                </h1>
                <p class="text-xs text-gray-500">Monitoreo en tiempo real de comprobantes, reclamos y oportunidades de cierre.</p>
            </div>
            <span class="bg-red-100 text-red-700 text-xs font-bold px-3 py-1 rounded-full border border-red-200">
                {{ alerts.filter(a => !a.is_resolved).length }} Alertas Pendientes
            </span>
        </div>

        <!-- Sin Alertas -->
        <div v-if="alerts.length === 0" class="bg-white p-12 rounded-2xl border text-center space-y-2 shadow-sm">
            <p class="text-4xl">✨</p>
            <p class="font-bold text-gray-700">Todo marcha perfecto</p>
            <p class="text-xs text-gray-400">No hay alertas críticas ni pagos pendientes de verificación en este momento.</p>
        </div>

        <!-- Lista de Tarjetas de Alertas -->
        <div class="space-y-4">
            <div 
                v-for="alert in alerts" 
                :key="alert.id" 
                :class="[
                    alert.is_resolved ? 'opacity-60 bg-gray-50 border-gray-300' : 
                    alert.type === 'pago_revision' ? 'bg-amber-50/60 border-amber-500' :
                    alert.type === 'riesgo_reclamo' ? 'bg-red-50/60 border-red-500' : 'bg-green-50/60 border-green-500',
                    'border-l-4 rounded-r-2xl p-5 shadow-sm bg-white transition space-y-3 relative border'
                ]"
            >
                <!-- Cabecera de la Tarjeta -->
                <div class="flex justify-between items-start">
                    <div class="flex items-center gap-2">
                        <!-- Badges según Tipo -->
                        <span v-if="alert.type === 'pago_revision'" class="bg-amber-500 text-white text-[10px] uppercase font-bold px-2 py-0.5 rounded shadow-sm">
                            💳 Validación de Comprobante
                        </span>
                        <span v-else-if="alert.type === 'riesgo_reclamo'" class="bg-red-600 text-white text-[10px] uppercase font-bold px-2 py-0.5 rounded shadow-sm">
                            🛑 IAPause - Riesgo de Reclamo
                        </span>
                        <span v-else class="bg-green-600 text-white text-[10px] uppercase font-bold px-2 py-0.5 rounded shadow-sm">
                            🎯 Oportunidad de Venta
                        </span>

                        <span class="text-xs text-gray-500 font-mono">{{ formatTime(alert.created_at) }}</span>
                    </div>

                    <!-- Enlace directo al Chat de WhatsApp -->
                    <Link 
                        :href="route('chat.show', alert.conversation_id)" 
                        class="bg-gray-800 hover:bg-gray-900 text-white text-xs font-bold px-3 py-1.5 rounded-xl transition flex items-center gap-1 shadow-sm"
                    >
                        💬 Ir al Chat &rarr;
                    </Link>
                </div>

                <!-- Cita Literal del Cliente -->
                <div class="bg-white p-3 rounded-xl border space-y-1">
                    <p class="text-[10px] font-bold text-gray-400 uppercase">Mensaje o evidencia clave del cliente:</p>
                    <p class="text-xs font-bold text-gray-800 font-mono">"{{ alert.key_message }}"</p>
                </div>

                <!-- Análisis y Contexto de la IA -->
                <div class="text-xs space-y-1 bg-white/50 p-3 rounded-xl border border-gray-100">
                    <p class="font-bold text-gray-700">🧠 Contexto / Análisis IA:</p>
                    <p class="text-gray-600 leading-relaxed">{{ alert.ai_context }}</p>
                </div>

                <!-- CASO ESPECIAL: Comprobante Adjunto de Yape/Plin -->
                <div v-if="alert.order && alert.order.payment_proof_photo" class="grid grid-cols-2 gap-4 bg-white p-3 rounded-xl border">
                    <div>
                        <p class="text-[10px] font-bold text-gray-400 uppercase mb-2">Comprobante Enviado:</p>
                        <img :src="'/storage/' + alert.order.payment_proof_photo" class="h-32 object-contain rounded-lg border bg-black/5" />
                    </div>
                    <div class="text-xs space-y-1 self-center">
                        <p><span class="font-bold text-gray-700">Monto Detectado:</span> <span class="font-mono text-green-600 font-bold">S/ {{ alert.order.total }}</span></p>
                        <p><span class="font-bold text-gray-700">Fecha:</span> {{ new Date(alert.order.created_at).toLocaleDateString('es-PE') }}</p>
                        <p><span class="font-bold text-gray-700">Método:</span> {{ alert.order.payment_method ? alert.order.payment_method.title : 'Yape / Plin' }}</p>
                    </div>
                </div>
                <!-- Si el pago es en efectivo, mostrar etiqueta y solo botón Aprobar -->
                <template v-if="alert.order?.payment_method?.type === 'efectivo'">
                    <div class="bg-green-50 p-3 rounded-xl border border-green-200 text-xs space-y-2">
                        <p><span class="font-bold text-green-700">Método de pago:</span> Efectivo (contra entrega)</p>
                        <p><span class="font-bold text-green-700">Monto:</span> S/ {{ alert.order.total }}</p>
                    </div>
                </template>

 <!-- Acciones Rápidas del Asesor -->
<div v-if="!alert.is_resolved" class="flex justify-end gap-2 pt-2 border-t">
    <template v-if="alert.type === 'pago_revision'">
        <!-- Si es efectivo, solo aprobar -->
        <template v-if="alert.order?.payment_method?.type === 'efectivo'">
            <button @click="openAssignModal(alert.order)" 
                    class="bg-green-600 hover:bg-green-700 text-white font-bold px-4 py-1.5 rounded-lg text-xs transition shadow-sm">
                🟢 Aprobar y Enviar a Delivery
            </button>
        </template>
        <!-- Si no, mostrar revisión de comprobante -->
        <template v-else>
            <button @click="rejectPayment(alert.id)" 
                    class="bg-red-100 text-red-700 hover:bg-red-200 font-bold px-3 py-1.5 rounded-lg text-xs transition">
                🔴 Rechazar Comprobante
            </button>
            <button @click="openAssignModal(alert.order)"
                    class="bg-green-600 hover:bg-green-700 text-white font-bold px-4 py-1.5 rounded-lg text-xs transition shadow-sm">
                🟢 Aprobar y Enviar a Delivery
            </button>
        </template>
    </template>
    <template v-else>
        <button @click="resolveAlert(alert.id)" 
                class="bg-gray-200 hover:bg-gray-300 text-gray-800 font-bold px-4 py-1.5 rounded-lg text-xs transition">
            ✅ Marcar como Atendido
        </button>
    </template>
    <button @click="openOrderModal(alert.order)" class="bg-blue-100 text-blue-700 px-3 py-1 rounded text-xs">
        📋 Ver Orden
    </button>
</div></div></div>

        <!-- Modal de Orden (solo lectura) -->
        <OrderCardModal 
            v-if="showOrderModal"
            :is-open="showOrderModal" 
            :existing-order="selectedOrder"
            :read-only="true"
            :payment-methods="paymentMethods"
            @close="showOrderModal = false" 
        />
    </div>
    <AssignDeliveryModal 
    v-if="showAssignModal"
    :order="selectedOrderForAssign"
    @close="showAssignModal = false"
/>
    </AuthenticatedLayout>
</template>