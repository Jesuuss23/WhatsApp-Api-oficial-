<script setup>
import { ref, onMounted } from 'vue';
import { useForm } from '@inertiajs/vue3';

const props = defineProps({
    order: Object,
});
const emit = defineEmits(['close']);

const deliveryUsers = ref([]);
const form = useForm({
    repartidor_id: null,
});

onMounted(async () => {
    try {
        const res = await fetch('/api/delivery-users');
        deliveryUsers.value = await res.json();
    } catch (e) {
        console.error(e);
    }
});

const assign = () => {
    form.post(route('orders.assignDelivery', { order: props.order.id }), {
        onSuccess: () => emit('close'),
    });
};
</script>

<template>
    <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
        <div class="bg-white rounded-xl max-w-md w-full p-6 shadow-2xl relative space-y-4">
            <h3 class="text-lg font-bold">📦 Asignar Repartidor</h3>
            <div class="text-xs space-y-2">
                <p><strong>Cliente:</strong> {{ order.client_name }}</p>
                <p><strong>Dirección:</strong> {{ order.address }}</p>
                <p><strong>Pedido:</strong> {{ order.order_details }}</p>
                <p><strong>Total:</strong> S/ {{ order.total }}</p>
            </div>
            <div>
                <label class="font-semibold text-xs">Seleccionar Repartidor</label>
                <select v-model="form.repartidor_id" class="w-full border rounded p-2 text-xs mt-1">
                    <option :value="null">Elegir repartidor...</option>
                    <option v-for="user in deliveryUsers" :key="user.id" :value="user.id">
                        {{ user.name }}
                    </option>
                </select>
            </div>
            <div class="flex justify-end gap-2">
                <button @click="$emit('close')" class="bg-gray-200 px-4 py-2 rounded text-xs">Cancelar</button>
                <button @click="assign" :disabled="!form.repartidor_id" class="bg-green-600 text-white px-4 py-2 rounded text-xs">Asignar y Enviar</button>
            </div>
        </div>
    </div>
</template>