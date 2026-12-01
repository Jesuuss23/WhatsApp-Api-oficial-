<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { UiButton, UiField, UiInput } from '@/Components/ui';

const form = useForm({ password: '' });
const submit = () => form.post(route('password.confirm'), { onFinish: () => form.reset() });
</script>

<template>
    <GuestLayout title="Confirma tu contraseña" description="Es una zona protegida: confirma tu contraseña para continuar.">
        <Head title="Confirmar contraseña" />
        <form class="space-y-4" @submit.prevent="submit">
            <UiField label="Contraseña" for="password" :error="form.errors.password">
                <UiInput id="password" v-model="form.password" type="password" required autofocus autocomplete="current-password" />
            </UiField>
            <UiButton type="submit" variant="primary" block :loading="form.processing">Confirmar</UiButton>
        </form>
    </GuestLayout>
</template>
