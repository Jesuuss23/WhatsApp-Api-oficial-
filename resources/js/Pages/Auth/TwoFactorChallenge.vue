<script setup>
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { KeyRound, Smartphone } from 'lucide-vue-next';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { UiButton, UiCheckbox, UiField, UiInput } from '@/Components/ui';

defineProps({ trustDays: { type: Number, default: 0 } });

const useRecovery = ref(false);
const form = useForm({ code: '', recovery_code: '', trust_device: false });

function toggle() {
    useRecovery.value = !useRecovery.value;
    form.reset('code', 'recovery_code');
    form.clearErrors();
}
const submit = () => form.post(route('two-factor.challenge'), { onFinish: () => form.reset('code', 'recovery_code') });
</script>

<template>
    <GuestLayout title="Verificación en dos pasos" :description="useRecovery ? 'Escribe uno de tus códigos de recuperación.' : 'Abre tu app de autenticación y escribe el código de 6 dígitos.'">
        <Head title="Verificación en dos pasos" />
        <form class="space-y-4" @submit.prevent="submit">
            <UiField v-if="!useRecovery" label="Código" for="code" :error="form.errors.code">
                <UiInput id="code" v-model="form.code" :icon="Smartphone" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123 456" class="text-center tracking-[0.3em]" autofocus required />
            </UiField>
            <UiField v-else label="Código de recuperación" for="recovery_code" :error="form.errors.recovery_code">
                <UiInput id="recovery_code" v-model="form.recovery_code" :icon="KeyRound" autocomplete="off" placeholder="ABCDE-12345" class="font-mono uppercase" autofocus required />
            </UiField>
            <UiCheckbox v-if="trustDays" v-model="form.trust_device" :label="`Confiar en este dispositivo ${trustDays} días`" description="No marques esto en una computadora compartida." />
            <UiButton type="submit" variant="primary" size="lg" block :loading="form.processing">Verificar</UiButton>
            <div class="flex items-center justify-between text-xs">
                <button type="button" class="font-medium text-primary hover:underline" @click="toggle">{{ useRecovery ? 'Usar el código del celular' : 'Perdí el celular: usar un código de recuperación' }}</button>
                <Link :href="route('login')" class="text-fg-subtle hover:underline">Volver</Link>
            </div>
        </form>
    </GuestLayout>
</template>
