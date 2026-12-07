<script setup>
import { defineAsyncComponent, ref, watch, computed } from 'vue';
import { useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { Banknote, Link2, MapPin, Search, Trash2 } from 'lucide-vue-next';
// El mapa se carga solo al abrirlo.
const LocationPicker = defineAsyncComponent(() => import('@/Components/Map/LocationPicker.vue'));
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiField from '@/Components/ui/UiField.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiSelect from '@/Components/ui/UiSelect.vue';
import UiTextarea from '@/Components/ui/UiTextarea.vue';
import { money } from '@/lib/format';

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
    delivery_lat: null,
    delivery_lng: null,
});

// Pin de la entrega: parte de la ubicación que mandó el cliente, un enlace o el distrito.
const showPin = ref(false);
const pin = ref(null);
const pinHint = ref('');
const pinLoading = ref(false);
async function openPin() {
    showPin.value = true;
    if (pin.value) return;
    pinLoading.value = true;
    try {
        const { data } = await axios.get(route('orders.location.suggest'), {
            params: { conversation_id: props.conversation?.id, address: form.address, district: form.district },
        });
        pin.value = { lat: data.lat, lng: data.lng };
        pinHint.value = data.label;
    } catch {
        pin.value = { lat: -12.0464, lng: -77.0428 };
    } finally {
        pinLoading.value = false;
    }
}
watch(pin, (v) => {
    form.delivery_lat = v?.lat ?? null;
    form.delivery_lng = v?.lng ?? null;
});
function clearPin() {
    pin.value = null;
    showPin.value = false;
}

const onDistrictChange = () => {
    if (!props.deliveryZones) return;
    const matchedZone = props.deliveryZones.find(zone =>
        zone.districts && zone.districts.includes(form.district)
    );
    if (matchedZone) {
        form.delivery_cost = matchedZone.cost;
    }
};

const districts = computed(() => [...new Set((props.deliveryZones || []).flatMap((z) => z.districts || []))].sort());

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
    <UiModal :show="isOpen" size="lg" :title="readOnly ? `Pedido #${existingOrder?.id ?? ''}` : 'Nuevo pedido'" :description="readOnly ? null : 'El total se vuelve a calcular en el servidor al guardar.'" @close="emit('close')">
        <form id="order-form" class="space-y-4" @submit.prevent="readOnly ? updatePaymentOrder() : submitOrder()">
            <div class="grid gap-3 sm:grid-cols-2">
                <UiField label="Cliente" required :error="form.errors.client_name">
                    <UiInput v-model="form.client_name" required :disabled="readOnly" />
                </UiField>
                <UiField label="Teléfono" required :error="form.errors.phone">
                    <UiInput v-model="form.phone" required :disabled="readOnly" />
                </UiField>
            </div>

            <UiField v-if="!readOnly" label="Productos" required :error="form.errors.order_details">
                <div class="relative">
                    <UiInput v-model="searchQuery" :icon="Search" placeholder="Buscar producto del catálogo" @focus="showDropdown = searchResults.length > 0" />
                    <ul v-if="showDropdown" class="absolute z-10 mt-1 max-h-48 w-full overflow-y-auto rounded-lg border border-line bg-surface py-1 shadow-pop">
                        <li v-for="product in searchResults" :key="product.id">
                            <button type="button" class="flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-subtle" @click="addProduct(product)">
                                <span class="text-fg">{{ product.nombre }} <span class="text-fg-subtle">· {{ product.unidad }}</span></span>
                                <span class="tabular-nums text-fg-muted">{{ money(product.precio) }}</span>
                            </button>
                        </li>
                    </ul>
                </div>
                <ul v-if="selectedProducts.length" class="mt-2 divide-y divide-line rounded-lg border border-line">
                    <li v-for="(p, index) in selectedProducts" :key="p.id || index" class="flex items-center gap-3 px-3 py-2 text-sm">
                        <span class="min-w-0 flex-1 truncate text-fg">{{ p.nombre }}</span>
                        <input v-model.number="p.cantidad" type="number" min="0.5" step="0.5" class="ui-input w-20 py-1 text-center" :aria-label="'Cantidad de ' + p.nombre" />
                        <span class="w-28 text-right text-xs tabular-nums text-fg-muted">{{ p.unidad === 'kilo' ? 'kg' : 'u' }} × {{ money(p.precio) }}</span>
                        <span class="w-20 text-right font-medium tabular-nums text-fg">{{ money(p.precio * p.cantidad) }}</span>
                        <button type="button" class="text-fg-subtle hover:text-danger" :aria-label="'Quitar ' + p.nombre" @click="removeProduct(index)"><Trash2 class="h-4 w-4" /></button>
                    </li>
                </ul>
                <p v-else class="mt-1 text-xs text-fg-subtle">Agrega al menos un producto.</p>
            </UiField>
            <UiField v-else label="Productos">
                <p class="whitespace-pre-line rounded-lg bg-subtle p-3 text-sm text-fg">{{ form.order_details }}</p>
            </UiField>

            <div class="grid gap-3 sm:grid-cols-2">
                <UiField label="Distrito" required :error="form.errors.district">
                    <UiInput v-model="form.district" list="order-districts" required :disabled="readOnly" @change="onDistrictChange" />
                    <datalist id="order-districts"><option v-for="d in districts" :key="d" :value="d" /></datalist>
                </UiField>
                <UiField label="Método de pago" :error="form.errors.payment_method_id">
                    <UiSelect v-model="form.payment_method_id" :disabled="readOnly && !canEditPayment" placeholder="Seleccionar">
                        <option v-for="method in paymentMethods" :key="method.id" :value="method.id">{{ method.title }} ({{ method.type }})</option>
                    </UiSelect>
                </UiField>
            </div>
            <UiField v-if="form.payment_method_id && !isEfectivo && (!readOnly || canEditPayment)" label="Comprobante de pago (foto)" :error="form.errors.payment_proof">
                <input type="file" accept="image/*" class="block w-full text-sm text-fg-muted file:mr-3 file:rounded-lg file:border-0 file:bg-subtle file:px-3 file:py-2 file:text-sm file:font-medium file:text-fg hover:file:bg-line" @input="form.payment_proof = $event.target.files[0]" />
            </UiField>
            <p v-if="isEfectivo" class="flex items-center gap-2 text-xs font-medium text-success"><Banknote class="h-4 w-4" /> El cliente paga en efectivo al recibir.</p>

            <UiField label="Dirección exacta" required :error="form.errors.address">
                <UiInput v-model="form.address" required :disabled="readOnly" />
            </UiField>
            <UiField label="Referencia">
                <UiInput v-model="form.reference" :disabled="readOnly" />
            </UiField>
            <div v-if="!readOnly" class="rounded-xl border border-line p-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="flex items-center gap-2 text-sm font-medium text-fg">
                        <MapPin class="h-4 w-4 text-primary" /> Ubicación en el mapa
                        <span v-if="pin && showPin" class="text-xs font-normal text-success">Se guardará como pin confirmado</span>
                        <span v-else class="text-xs font-normal text-fg-subtle">Opcional: ayuda al repartidor y a la ruta</span>
                    </p>
                    <UiButton v-if="!showPin" size="xs" variant="soft" :icon="MapPin" @click="openPin">Marcar en el mapa</UiButton>
                    <UiButton v-else size="xs" variant="ghost" @click="clearPin">Quitar pin</UiButton>
                </div>
                <template v-if="showPin">
                    <p v-if="pinHint" class="mt-2 text-xs text-fg-subtle">Punto de partida: {{ pinHint }}. Ajústalo a la dirección exacta.</p>
                    <div v-if="pinLoading" class="mt-2 h-60 animate-pulse rounded-lg bg-subtle" />
                    <LocationPicker v-else v-model="pin" class="mt-2" height="15rem" />
                    <p v-if="form.errors.delivery_lat" class="mt-1 text-xs text-danger">{{ form.errors.delivery_lat }}</p>
                </template>
            </div>
            <UiField label="Notas del pedido">
                <UiTextarea v-model="form.context" rows="2" placeholder="Resumen, horario de entrega, observaciones…" :disabled="readOnly" />
            </UiField>

            <div class="space-y-2 rounded-xl border border-line bg-subtle/50 p-4 text-sm">
                <div class="flex items-center justify-between">
                    <span class="text-fg-muted">Subtotal</span>
                    <input v-model.number="subtotalCalculado" type="number" step="0.1" min="0" class="ui-input w-32 py-1 text-right font-medium tabular-nums" :disabled="readOnly" aria-label="Subtotal" />
                </div>
                <div class="flex items-center justify-between">
                    <span class="text-fg-muted">Envío</span>
                    <input v-model.number="form.delivery_cost" type="number" step="0.1" min="0" class="ui-input w-32 py-1 text-right tabular-nums" required :disabled="readOnly" aria-label="Costo de envío" />
                </div>
                <div class="flex items-center justify-between border-t border-line pt-2">
                    <span class="font-medium text-fg">Total a cobrar</span>
                    <span class="text-lg font-semibold tabular-nums text-primary">{{ money(computedTotal) }}</span>
                </div>
            </div>
        </form>

        <template #footer>
            <UiButton v-if="readOnly && canCreateLink" :icon="Link2" class="mr-auto" @click="copyPaymentLink">{{ linkState || 'Copiar link de pago' }}</UiButton>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton v-if="!readOnly" type="submit" form="order-form" variant="primary" :loading="form.processing" :disabled="!selectedProducts.length">Registrar pedido</UiButton>
            <UiButton v-else-if="canEditPayment" type="submit" form="order-form" variant="primary" :loading="form.processing">Guardar pago</UiButton>
        </template>
    </UiModal>
</template>
