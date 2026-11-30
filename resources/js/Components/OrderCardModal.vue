<script setup>
import { ref, watch, computed } from 'vue';
import { useForm } from '@inertiajs/vue3';
import axios from 'axios';

const props = defineProps({
    isOpen: Boolean,
    conversation: Object,
    contact: Object,
    paymentMethods: Array,
    deliveryZones: Array,
    existingOrder: Object,
    readOnly: { type: Boolean, default: false }, 
});

const isFullyReadOnly = computed(() => props.readOnly && props.existingOrder?.payment_proof_photo);
const canEditPayment = computed(() => props.readOnly && !props.existingOrder?.payment_proof_photo);
const emit = defineEmits(['close']);

// Link de pago en línea (Culqi) para compartir con el cliente.
const linkState = ref(null);
const canCreateLink = computed(() => props.existingOrder && ['pendiente_pago', 'pago_revision'].includes(props.existingOrder.status));
async function copyPaymentLink() {
    linkState.value = 'Generando…';
    try {
        const { data } = await axios.post(route('orders.payment-link', props.existingOrder.id));
        await navigator.clipboard?.writeText(data.url);
        linkState.value = `Link copiado (S/ ${Number(data.amount).toFixed(2)})`;
    } catch (e) {
        linkState.value = e.response?.data?.message || 'No se pudo generar el link.';
    }
}

const isEfectivo = computed(() => {
    const method = props.paymentMethods.find(m => m.id === form.payment_method_id);
    return method?.type === 'efectivo';
});

// Productos seleccionados en la ficha (Usando ref de forma segura)
const selectedProducts = ref([]);
const searchQuery = ref('');
const searchResults = ref([]);
const showDropdown = ref(false);

const manualSubtotal = ref(null);

// Búsqueda de productos de forma segura
watch(searchQuery, async (val) => {
    if (!val || val.length < 1) {
        searchResults.value = [];
        showDropdown.value = false;
        return;
    }
    try {
        const res = await fetch(`/api/products/search?q=${encodeURIComponent(val)}`);
        if (res.ok) {
            searchResults.value = await res.json();
            showDropdown.value = searchResults.value.length > 0;
        }
    } catch (e) {
        searchResults.value = [];
    }
});

function addProduct(product) {
    // Evitamos duplicados exactos o creamos una copia limpia del objeto
    const existing = selectedProducts.value.find(p => p.id === product.id);
    if (existing) {
        existing.cantidad += 1;
    } else {
        selectedProducts.value.push({
            id: product.id,
            nombre: product.nombre,
            unidad: product.unidad,
            precio: parseFloat(product.precio) || 0,
            cantidad: 1
        });
    }
    searchQuery.value = '';
    showDropdown.value = false;
    manualSubtotal.value = null;
}

function removeProduct(index) {
    selectedProducts.value.splice(index, 1);
    manualSubtotal.value = null;
}

// Subtotal calculado automáticamente o editado de forma manual
const subtotalCalculado = computed({
    get() {
        if (props.readOnly && props.existingOrder) return parseFloat(props.existingOrder.subtotal) || 0;
        if (manualSubtotal.value !== null) return manualSubtotal.value;
        return selectedProducts.value.reduce((sum, p) => sum + ((parseFloat(p.precio) || 0) * (parseFloat(p.cantidad) || 0)), 0);
    },
    set(val) {
        manualSubtotal.value = parseFloat(val) || 0;
    }
});

const form = useForm({
    conversation_id: props.conversation?.id || null,
    contact_id: props.contact?.id || null,
    client_name: props.readOnly ? (props.existingOrder?.client_name || '') : (props.contact?.nombre_whatsapp || props.contact?.nombre_personalizado || ''),
    phone: props.readOnly ? (props.existingOrder?.phone || '') : (props.contact?.whatsapp_id || ''),
    address: props.existingOrder?.address || '',
    district: props.existingOrder?.district || '',
    reference: props.existingOrder?.reference || '',
    order_details: props.existingOrder?.order_details || '',
    subtotal: 0,
    delivery_cost: props.existingOrder?.delivery_cost || 0,
    total: 0,
    payment_method_id: props.existingOrder?.payment_method_id || null,
    seller_type: props.existingOrder?.seller_type || 'humano',
    context: props.existingOrder?.context || '',
    payment_proof: null,
});

const onDistrictChange = () => {
    if (!props.deliveryZones) return;
    const matchedZone = props.deliveryZones.find(zone =>
        zone.districts && zone.districts.includes(form.district)
    );
    if (matchedZone) {
        form.delivery_cost = matchedZone.cost;
    }
};

const computedTotal = computed(() => {
    const sub = subtotalCalculado.value || 0;
    const del = parseFloat(form.delivery_cost) || 0;
    return (sub + del).toFixed(2);
});

const submitOrder = () => {
    const lineas = selectedProducts.value.map(p =>
        `${p.cantidad}${p.unidad === 'kilo' ? 'kg' : 'u'} de ${p.nombre} (S/ ${(p.precio * p.cantidad).toFixed(2)})`
    );
    form.order_details = lineas.join('\n');
    form.subtotal = subtotalCalculado.value;
    form.total = computedTotal.value;
    form.conversation_id = props.conversation?.id;
    form.contact_id = props.contact?.id;

    form.post(route('orders.store'), {
        onSuccess: () => {
            emit('close');
        }
    });
};

const updatePaymentOrder = () => {
    form.post(route('orders.updatePayment', { order: props.existingOrder.id }), {
        _method: 'PUT',
        onSuccess: () => emit('close'),
    });
};
</script>

<template>
    <div v-if="isOpen" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl relative space-y-4 max-h-[90vh] overflow-y-auto">
            <div class="flex justify-between items-center border-b pb-3">
                <h3 class="text-lg font-bold text-gray-800 flex items-center gap-2">
                    {{ readOnly ? '📋 Detalle de Orden' : '🛍️ Ficha de Pedido / Venta' }}
                </h3>
                <button @click="$emit('close')" class="text-gray-400 hover:text-gray-600 font-bold text-xl">&times;</button>
            </div>

            <form @submit.prevent="readOnly ? updatePaymentOrder() : submitOrder()" class="space-y-3 text-xs">
                <!-- Cliente & Teléfono -->
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="font-semibold text-gray-700">Nombre del Cliente *</label>
                        <input v-model="form.client_name" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" required :disabled="readOnly" />
                    </div>
                    <div>
                        <label class="font-semibold text-gray-700">Teléfono Contacto *</label>
                        <input v-model="form.phone" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" required :disabled="readOnly" />
                    </div>
                </div>

                <!-- Selector de productos con búsqueda -->
                <div v-if="!readOnly">
                    <label class="font-semibold text-gray-700">Productos *</label>
                    <div class="relative">
                        <input v-model="searchQuery" type="text" placeholder="Buscar producto..." class="w-full border rounded-lg p-2 mt-1" @focus="showDropdown = searchResults.length > 0" />
                        <div v-if="showDropdown" class="absolute z-10 bg-white border rounded-lg mt-1 w-full max-h-40 overflow-y-auto shadow">
                            <div v-for="product in searchResults" :key="product.id" @click="addProduct(product)" class="p-2 hover:bg-gray-100 cursor-pointer text-xs">
                                {{ product.nombre }} ({{ product.unidad }}) - S/ {{ product.precio }}
                            </div>
                        </div>
                    </div>

                    <div v-if="selectedProducts.length > 0" class="mt-2 space-y-1">
                        <div v-for="(p, index) in selectedProducts" :key="p.id || index" class="flex items-center gap-2 bg-gray-50 p-2 rounded-lg">
                            <span class="flex-1 text-xs">{{ p.nombre }}</span>
                            <input v-model.number="p.cantidad" type="number" min="1" step="0.5" class="w-16 border rounded p-1 text-xs text-center" />
                            <span class="text-xs text-gray-500">{{ p.unidad === 'kilo' ? 'kg' : 'u' }} x S/ {{ p.precio }} = S/ {{ (p.precio * p.cantidad).toFixed(2) }}</span>
                            <button type="button" @click="removeProduct(index)" class="text-red-500 text-xs">✕</button>
                        </div>
                    </div>
                    <p v-if="selectedProducts.length === 0" class="text-xs text-gray-400 mt-1">No has seleccionado ningún producto.</p>
                </div>
                <div v-else>
                    <label class="font-semibold text-gray-700">Productos</label>
                    <p class="text-xs text-gray-700 whitespace-pre-line">{{ form.order_details }}</p>
                </div>

                <!-- Dirección, Distrito y Referencia -->
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="font-semibold text-gray-700">Distrito *</label>
                        <input v-model="form.district" @change="onDistrictChange" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" required :disabled="readOnly" />
                    </div>
                    <div>
                        <label class="font-semibold text-gray-700">Método de Pago</label>
                        <select v-model="form.payment_method_id" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" :disabled="readOnly && !canEditPayment">
                            <option :value="null">Seleccionar Pago</option>
                            <option v-for="method in paymentMethods" :key="method.id" :value="method.id">
                                {{ method.title }} ({{ method.type.toUpperCase() }})
                            </option>
                        </select>
                        <div v-if="form.payment_method_id && !isEfectivo">
                            <label class="font-semibold text-gray-700">Comprobante de Pago (foto)</label>
                            <input type="file" accept="image/*" @input="form.payment_proof = $event.target.files[0]"
                                class="w-full border rounded p-2 mt-1 text-xs" />
                        </div>
                        <div v-if="isEfectivo" class="text-xs text-green-600 font-semibold mt-1">
                            💵 El cliente pagará en efectivo al recibir el pedido.
                        </div>
                    </div>
                </div>

                <!-- Contexto -->
                <div>
                    <label class="font-semibold text-gray-700 flex items-center justify-between">
                        <span>Contexto / Resumen</span>
                        <button v-if="!readOnly" type="button" class="text-xs bg-purple-100 text-purple-700 px-2 py-0.5 rounded hover:bg-purple-200">
                            🤖 Generar con IA
                        </button>
                    </label>
                    <textarea v-model="form.context" rows="2" class="w-full border rounded-lg p-2 mt-1 text-xs" placeholder="Resumen del pedido, notas, etc." :disabled="readOnly"></textarea>
                </div>

                <div>
                    <label class="font-semibold text-gray-700">Dirección Exacta *</label>
                    <input v-model="form.address" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" required :disabled="readOnly" />
                </div>

                <div>
                    <label class="font-semibold text-gray-700">Referencia de Entrega</label>
                    <input v-model="form.reference" type="text" class="w-full border rounded-lg p-2 mt-1 focus:ring-2 focus:ring-green-500" :disabled="readOnly" />
                </div>

                <!-- Montos -->
                <div class="bg-gray-50 p-3 rounded-lg border space-y-2">
                    <div class="flex justify-between items-center">
                        <span class="text-gray-600">Subtotal Productos (S/):</span>
                        <input 
                            v-model.number="subtotalCalculado" 
                            type="number" 
                            step="0.10" 
                            class="w-28 text-right border rounded p-1 font-bold text-gray-800 bg-white" 
                            :disabled="readOnly" 
                        />
                    </div>
                    <div class="flex justify-between items-center">
                        <span class="text-gray-600">Costo de Envío (S/):</span>
                        <input v-model.number="form.delivery_cost" type="number" step="0.10" class="w-28 text-right border rounded p-1 bg-white" required :disabled="readOnly" />
                    </div>
                    <div class="flex justify-between items-center font-bold text-sm text-gray-800 border-t pt-2">
                        <span>Total a Cobrar:</span>
                        <span class="text-green-600 font-extrabold text-base">S/ {{ computedTotal }}</span>
                    </div>
                </div>

                <!-- Botones -->
                <div v-if="!readOnly">
                    <button 
                        type="submit" 
                        :disabled="form.processing || selectedProducts.length === 0"
                        class="w-full bg-green-600 hover:bg-green-700 text-white font-bold py-3 rounded-xl transition shadow-md flex items-center justify-center gap-2 text-sm"
                    >
                        <span v-if="form.processing">Procesando...</span>
                        <span v-else>🚀 Confirmar Venta y Enviar a Revisión</span>
                    </button>
                </div>
                <div v-else>
                    <button 
                        type="submit" 
                        :disabled="form.processing"
                        class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-3 rounded-xl transition shadow-md flex items-center justify-center gap-2 text-sm"
                    >
                        💳 Actualizar Información de Pago
                    </button>
                    <button v-if="canCreateLink" type="button" @click="copyPaymentLink"
                            class="mt-2 w-full border border-emerald-600 text-emerald-700 hover:bg-emerald-50 font-bold py-2.5 rounded-xl text-sm">
                        🔗 {{ linkState || 'Copiar link de pago en línea' }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>