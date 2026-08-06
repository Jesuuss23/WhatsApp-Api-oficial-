<template>
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-5xl mx-auto space-y-6 bg-gray-50/50 min-h-screen">
            
            <!-- Encabezado Principal -->
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h1 class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight flex items-center gap-2">
                        <span>🚨</span> Centro de Alertas e Insights de IA
                    </h1>
                    <p class="text-xs sm:text-sm text-gray-500 mt-0.5">Monitoreo en tiempo real de comprobantes, reclamos y oportunidades de cierre.</p>
                </div>
                
                <!-- Badge de Contador -->
                <div class="flex items-center justify-start sm:justify-end">
                    <span class="bg-red-50 text-red-700 text-xs font-bold px-3 py-1.5 rounded-xl border border-red-200/80 shadow-2xs flex items-center gap-1.5">
                        <span class="h-2 w-2 rounded-full bg-red-600 animate-pulse"></span>
                        <span>{{ alerts.filter(a => !a.is_resolved).length }} Alertas Pendientes</span>
                    </span>
                </div>
            </div>

            <!-- Sin Alertas (Estado Vacío) -->
            <div v-if="alerts.length === 0" class="bg-white p-10 sm:p-14 rounded-2xl border border-gray-100 text-center space-y-3 shadow-2xs">
                <div class="h-16 w-16 bg-emerald-50 text-emerald-600 rounded-2xl flex items-center justify-center mx-auto text-3xl">
                    ✨
                </div>
                <h3 class="font-bold text-gray-900 text-base">Todo marcha perfecto</h3>
                <p class="text-xs text-gray-500 max-w-sm mx-auto">No hay alertas críticas ni pagos pendientes de verificación en este momento.</p>
            </div>

            <!-- Lista de Tarjetas de Alertas -->
            <div class="space-y-4">
                <div 
                    v-for="alert in alerts" 
                    :key="alert.id" 
                    :class="[
                        alert.is_resolved ? 'opacity-60 bg-gray-50/80 border-gray-300' : 
                        alert.type === 'pago_revision' ? 'bg-amber-50/40 border-amber-500' :
                        alert.type === 'riesgo_reclamo' ? 'bg-red-50/40 border-red-500' : 'bg-emerald-50/40 border-emerald-500',
                        'border-l-4 rounded-2xl p-4 sm:p-5 shadow-2xs bg-white transition-all space-y-3 relative border border-gray-100'
                    ]"
                >
                    <!-- Cabecera de la Tarjeta -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div class="flex items-center gap-2 flex-wrap">
                            <!-- Badges según Tipo -->
                            <span v-if="alert.type === 'pago_revision'" class="bg-amber-500 text-white text-[10px] uppercase font-bold px-2.5 py-1 rounded-lg shadow-2xs">
                                💳 Validación de Comprobante
                            </span>
                            <span v-else-if="alert.type === 'riesgo_reclamo'" class="bg-red-600 text-white text-[10px] uppercase font-bold px-2.5 py-1 rounded-lg shadow-2xs">
                                🛑 IAPause - Riesgo de Reclamo
                            </span>
                            <span v-else class="bg-emerald-600 text-white text-[10px] uppercase font-bold px-2.5 py-1 rounded-lg shadow-2xs">
                                🎯 Oportunidad de Venta
                            </span>

                            <span class="text-xs text-gray-400 font-mono font-medium">🕒 {{ formatTime(alert.created_at) }}</span>
                        </div>

                        <!-- Enlace directo al Chat de WhatsApp -->
                        <Link 
                            :href="route('chat.show', alert.conversation_id)" 
                            class="inline-flex items-center justify-center bg-gray-900 hover:bg-gray-800 active:bg-black text-white text-xs font-bold px-3.5 py-1.5 rounded-xl transition shadow-2xs gap-1.5 self-start sm:self-auto"
                        >
                            <span>💬 Ir al Chat</span>
                            <span>&rarr;</span>
                        </Link>
                    </div>

                    <!-- Cita Literal del Cliente -->
                    <div class="bg-gray-50/80 p-3 rounded-xl border border-gray-200/60 space-y-1">
                        <p class="text-[10px] font-bold text-gray-400 uppercase tracking-wider">Mensaje o evidencia clave del cliente:</p>
                        <p class="text-xs font-bold text-gray-900 font-mono leading-relaxed">"{{ alert.key_message }}"</p>
                    </div>

                    <!-- Análisis y Contexto de la IA -->
                    <div class="text-xs space-y-1 bg-white p-3 rounded-xl border border-gray-100 shadow-2xs">
                        <p class="font-bold text-gray-800 flex items-center gap-1">
                            <span>🧠</span> <span>Contexto / Análisis IA:</span>
                        </p>
                        <p class="text-gray-600 leading-relaxed">{{ alert.ai_context }}</p>
                    </div>

                    <!-- CASO ESPECIAL: Comprobante Adjunto de Yape/Plin (Adaptable para móvil) -->
                    <div v-if="alert.order && alert.order.payment_proof_photo" class="grid grid-cols-1 sm:grid-cols-2 gap-4 bg-gray-50/50 p-3.5 rounded-xl border border-gray-200/80">
                        <div class="flex flex-col items-start">
                            <p class="text-[10px] font-bold text-gray-400 uppercase tracking-wider mb-2">Comprobante Enviado:</p>
                            
                            <!-- Imagen Optimizada para Móvil y Desktop -->
                            <a :href="getStorageUrl(alert.order.payment_proof_photo)" target="_blank" class="block w-full max-w-[220px]">
                                <img 
                                    :src="getStorageUrl(alert.order.payment_proof_photo)" 
                                    alt="Comprobante de pago"
                                    loading="lazy"
                                    class="w-full h-auto max-h-48 object-contain rounded-xl border border-gray-200 bg-white p-1 shadow-2xs hover:opacity-95 transition" 
                                />
                            </a>
                        </div>
                        
                        <div class="text-xs space-y-1.5 self-center bg-white p-3 rounded-xl border border-gray-100 shadow-2xs w-full">
                            <p class="flex justify-between items-center border-b border-gray-100 pb-1">
                                <span class="font-bold text-gray-600">Monto Detectado:</span> 
                                <span class="font-mono text-emerald-600 font-bold text-sm">S/ {{ alert.order.total }}</span>
                            </p>
                            <p class="flex justify-between items-center border-b border-gray-100 pb-1">
                                <span class="font-bold text-gray-600">Fecha:</span> 
                                <span class="text-gray-800 font-medium">{{ new Date(alert.order.created_at).toLocaleDateString('es-PE') }}</span>
                            </p>
                            <p class="flex justify-between items-center">
                                <span class="font-bold text-gray-600">Método:</span> 
                                <span class="text-gray-800 font-medium">{{ alert.order.payment_method ? alert.order.payment_method.title : 'Yape / Plin' }}</span>
                            </p>
                        </div>
                    </div>

                    <!-- Si el pago es en efectivo -->
                    <template v-if="alert.order?.payment_method?.type === 'efectivo'">
                        <div class="bg-emerald-50/80 p-3 rounded-xl border border-emerald-200 text-xs space-y-1">
                            <p><span class="font-bold text-emerald-800">Método de pago:</span> Efectivo (contra entrega)</p>
                            <p><span class="font-bold text-emerald-800">Monto a cobrar:</span> <strong class="text-emerald-700 font-mono text-xs">S/ {{ alert.order.total }}</strong></p>
                        </div>
                    </template>

                    <!-- Acciones Rápidas del Asesor -->
                    <div v-if="!alert.is_resolved" class="flex flex-wrap items-center justify-end gap-2 pt-3 border-t border-gray-100">
                        
                        <template v-if="alert.type === 'pago_revision'">
                            <!-- Si es efectivo, solo aprobar -->
                            <template v-if="alert.order?.payment_method?.type === 'efectivo'">
                                <button @click="openAssignModal(alert.order)" 
                                        class="bg-emerald-600 hover:bg-emerald-700 active:bg-emerald-800 text-white font-bold px-4 py-2 rounded-xl text-xs transition shadow-2xs">
                                    🟢 Aprobar y Enviar a Delivery
                                </button>
                            </template>
                            <!-- Si no, mostrar revisión de comprobante -->
                            <template v-else>
                                <button @click="rejectPayment(alert.id)" 
                                        class="bg-red-50 hover:bg-red-100 text-red-700 font-bold px-3.5 py-2 rounded-xl text-xs transition border border-red-200/60">
                                    🔴 Rechazar Comprobante
                                </button>
                                <button @click="openAssignModal(alert.order)"
                                        class="bg-emerald-600 hover:bg-emerald-700 active:bg-emerald-800 text-white font-bold px-4 py-2 rounded-xl text-xs transition shadow-2xs">
                                    🟢 Aprobar y Enviar a Delivery
                                </button>
                            </template>
                        </template>

                        <template v-else>
                            <button @click="resolveAlert(alert.id)" 
                                    class="bg-gray-100 hover:bg-gray-200 text-gray-800 font-bold px-4 py-2 rounded-xl text-xs transition">
                                ✅ Marcar como Atendido
                            </button>
                        </template>

                        <button @click="openOrderModal(alert.order)" class="bg-blue-50 hover:bg-blue-100 text-blue-700 font-bold px-3.5 py-2 rounded-xl text-xs border border-blue-200/60 transition">
                            📋 Ver Orden
                        </button>
                    </div>
                </div>
            </div>

            <!-- Modal de Orden (solo lectura) -->
            <OrderCardModal 
                v-if="showOrderModal"
                :is-open="showOrderModal" 
                :existing-order="selectedOrder"
                :read-only="true"
                :payment-methods="paymentMethods"
                @close="showOrderModal = false" 
            />

            <!-- Modal Asignar Delivery -->
            <AssignDeliveryModal 
                v-if="showAssignModal"
                :order="selectedOrderForAssign"
                @close="showAssignModal = false"
            />
        </div>
    </AuthenticatedLayout>
</template>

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
    paymentMethods: Array,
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

// Helper para sanitizar y codificar correctamente las URLs de almacenamiento en móviles
const getStorageUrl = (path) => {
    if (!path) return '';
    if (path.startsWith('http')) return path;
    const cleanPath = path.startsWith('/') ? path : '/' + path;
    return encodeURI('/storage' + cleanPath);
};
</script>