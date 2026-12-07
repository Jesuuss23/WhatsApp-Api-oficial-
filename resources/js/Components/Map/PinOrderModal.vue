<script setup>
import { onMounted, ref } from 'vue';
import axios from 'axios';
import { Loader2 } from 'lucide-vue-next';
import LocationPicker from '@/Components/Map/LocationPicker.vue';
import { UiAlert, UiButton, UiModal } from '@/Components/ui';

/** Fijar o corregir el pin de la entrega de un pedido ya registrado. */
const props = defineProps({ order: { type: Object, required: true } });
const emit = defineEmits(['close', 'saved']);

const point = ref(props.order.location ? { lat: props.order.location.lat, lng: props.order.location.lng } : null);
const hint = ref(props.order.location?.label ?? null);
const loading = ref(!props.order.location);
const saving = ref(false);
const error = ref('');

onMounted(async () => {
    if (point.value) return;
    try {
        const { data } = await axios.get(route('orders.location.suggest'), { params: { address: props.order.address, district: props.order.district } });
        point.value = { lat: data.lat, lng: data.lng };
        hint.value = data.label;
    } finally {
        loading.value = false;
    }
});

async function save() {
    if (!point.value) return;
    saving.value = true;
    error.value = '';
    try {
        const { data } = await axios.put(route('orders.location.update', props.order.id), point.value);
        emit('saved', data.location);
        emit('close');
    } catch (e) {
        error.value = e.response?.data?.message || 'No se pudo guardar la ubicación.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <UiModal :show="true" size="lg" :title="`Ubicación del pedido #${order.id}`" :description="[order.client_name, order.address, order.district].filter(Boolean).join(' · ')" @close="emit('close')">
        <UiAlert v-if="error" tone="danger" class="mb-3">{{ error }}</UiAlert>
        <p v-if="hint" class="mb-2 text-xs text-fg-subtle">Punto de partida: {{ hint }}. Ajústalo a la dirección exacta.</p>
        <div v-if="loading" class="flex h-72 items-center justify-center text-fg-subtle"><Loader2 class="h-5 w-5 animate-spin" /></div>
        <LocationPicker v-else v-model="point" />
        <template #footer>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton variant="primary" :loading="saving" :disabled="!point" @click="save">Confirmar pin</UiButton>
        </template>
    </UiModal>
</template>
