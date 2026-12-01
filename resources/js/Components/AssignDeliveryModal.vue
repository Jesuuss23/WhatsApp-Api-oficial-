<script setup>
import { ref, onMounted } from 'vue';
import { useForm } from '@inertiajs/vue3';
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiField from '@/Components/ui/UiField.vue';
import UiSelect from '@/Components/ui/UiSelect.vue';
import { money } from '@/lib/format';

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
    <UiModal :title="`Asignar repartidor · pedido #${order.id}`" size="sm" @close="emit('close')">
        <dl class="mb-4 space-y-2 rounded-lg bg-subtle p-3 text-sm">
            <div class="flex gap-2"><dt class="w-20 shrink-0 text-fg-subtle">Cliente</dt><dd class="text-fg">{{ order.client_name }}</dd></div>
            <div class="flex gap-2"><dt class="w-20 shrink-0 text-fg-subtle">Dirección</dt><dd class="text-fg">{{ order.address }}</dd></div>
            <div class="flex gap-2"><dt class="w-20 shrink-0 text-fg-subtle">Pedido</dt><dd class="whitespace-pre-line text-fg">{{ order.order_details }}</dd></div>
            <div class="flex gap-2"><dt class="w-20 shrink-0 text-fg-subtle">Total</dt><dd class="font-semibold text-fg">{{ money(order.total) }}</dd></div>
        </dl>
        <UiField label="Repartidor" :error="form.errors.repartidor_id">
            <UiSelect v-model="form.repartidor_id" placeholder="Elegir repartidor">
                <option v-for="user in deliveryUsers" :key="user.id" :value="user.id">{{ user.name }}</option>
            </UiSelect>
        </UiField>
        <template #footer>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton variant="primary" :disabled="!form.repartidor_id" :loading="form.processing" @click="assign">Asignar y avisar</UiButton>
        </template>
    </UiModal>
</template>
