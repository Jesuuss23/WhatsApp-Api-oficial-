<script setup>
import { ref, watch, computed } from 'vue';
import { useForm, Link } from '@inertiajs/vue3';


const props = defineProps({
    isOpen: Boolean,
    conversation: Object,
    contact: Object,
    paymentMethods: Array,
    deliveryZones: Array,
    existingOrder: Object
});

const emit = defineEmits(['close']);

const form = useForm({
    conversation_id: props.conversation?.id || null,
    contact_id: props.contact?.id || null,
    client_name: props.existingOrder?.client_name || props.contact?.name || '',
    phone: props.existingOrder?.phone || props.contact?.phone || '',
    address: props.existingOrder?.address || '',
    district: props.existingOrder?.district || '',
    reference: props.existingOrder?.reference || '',
    order_details: props.existingOrder?.order_details || '',
    subtotal: props.existingOrder?.subtotal || 0,
    delivery_cost: props.existingOrder?.delivery_cost || 0,
    total: 0,
    payment_method_id: props.existingOrder?.payment_method_id || null,
    seller_type: 'humano',
});

// Calcular total automáticamente
const computedTotal = computed(() => {
    const sub = parseFloat(form.subtotal) || 0;
    const del = parseFloat(form.delivery_cost) || 0;
    return (sub + del).toFixed(2);
});

// Auto-seleccionar costo de envío al cambiar de distrito
const onDistrictChange = () => {
    if (!props.deliveryZones) return;
    const matchedZone = props.deliveryZones.find(zone => 
        zone.districts && zone.districts.includes(form.district)
    );
    if (matchedZone) {
        form.delivery_cost = matchedZone.cost;
    }
};

const submitOrder = () => {
    form.total = computedTotal.value;
    form.conversation_id = props.conversation.id;
    form.contact_id = props.contact.id;

    form.post(route('orders.store'), {
        onSuccess: () => {
            emit('close');
        }
    });
};
</script>

<template>
    <div v-if="isOpen" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl relative space-y-4 max-h-[90vh] overflow-y-auto">
            <div class="flex justify-between items-center border-b pb-3">
                <h3 class="text-lg font-bold text-gray-800 flex items-center gap-2">
                    🛍️ Ficha de Pedido / Venta
                </h3>
                <button @click="$emit('close')" class="text-gray-400 hover:text-gray-600 font-bold text-xl">&times;</button>
            </div>

            <form @submit.prevent="submitOrder" class="space-y-3 text-xs">
                <!-- Cliente & Teléfono -->
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="font-semibold text-gray-700">Nombre del Cliente *</label>
                        <input v-model="form.client_name" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" required />
                    </div>
                    <div>
                        <label class="font-semibold text-gray-700">Teléfono Contacto *</label>
                        <input v-model="form.phone" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" required />
                    </div>
                </div>

                <!-- Detalles del Pedido -->
                <div>
                    <label class="font-semibold text-gray-700">Productos y Cantidades *</label>
                    <textarea v-model="form.order_details" rows="2" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" placeholder="Ej: 2x Caldo de Huesos Res (1L)" required></textarea>
                </div>

                <!-- Dirección, Distrito y Referencia -->
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="font-semibold text-gray-700">Distrito *</label>
                        <input v-model="form.district" @change="onDistrictChange" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" placeholder="Ej: Miraflores, SJL" required />
                    </div>
                    <div>
                        <label class="font-semibold text-gray-700">Método de Pago</label>
                        <select v-model="form.payment_method_id" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500">
                            <option :value="null">Seleccionar Pago</option>
                            <option v-for="method in paymentMethods" :key="method.id" :value="method.id">
                                {{ method.title }} ({{ method.type.toUpperCase() }})
                            </option>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="font-semibold text-gray-700">Dirección Exacta *</label>
                    <input v-model="form.address" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" placeholder="Av. Principal 123, Int 4" required />
                </div>

                <div>
                    <label class="font-semibold text-gray-700">Referencia de Entrega</label>
                    <input v-model="form.reference" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" placeholder="Frente al parque / Portón negro" />
                </div>

                <!-- Montos -->
                <div class="bg-gray-50 p-3 rounded-lg border space-y-2">
                    <div class="flex justify-between items-center">
                        <span class="text-gray-600">Subtotal Productos (S/):</span>
                        <input v-model.number="form.subtotal" type="number" step="0.10" class="w-24 text-right border rounded p-1" required />
                    </div>
                    <div class="flex justify-between items-center">
                        <span class="text-gray-600">Costo de Envío (S/):</span>
                        <input v-model.number="form.delivery_cost" type="number" step="0.10" class="w-24 text-right border rounded p-1" required />
                    </div>
                    <div class="flex justify-between items-center font-bold text-sm text-gray-800 border-t pt-2">
                        <span>Total a Cobrar:</span>
                        <span class="text-green-600 font-extrabold text-base">S/ {{ computedTotal }}</span>
                    </div>
                </div>

                <!-- Botón Acción -->
                <button 
                    type="submit" 
                    :disabled="form.processing"
                    class="w-full bg-green-600 hover:bg-green-700 text-white font-bold py-3 rounded-xl transition shadow-md flex items-center justify-center gap-2 text-sm"
                >
                    <span v-if="form.processing">Procesando...</span>
                    <span v-else>🚀 Confirmar Venta y Enviar a Delivery</span>
                </button>
            </form>
        </div>
    </div>
</template>