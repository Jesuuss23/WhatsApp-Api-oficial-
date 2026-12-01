<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { UiButton, UiField, UiInput } from '@/Components/ui';

const props = defineProps({ email: { type: String, required: true }, token: { type: String, required: true } });
const form = useForm({ token: props.token, email: props.email, password: '', password_confirmation: '' });
const submit = () => form.post(route('password.store'), { onFinish: () => form.reset('password', 'password_confirmation') });
</script>

<template>
    <GuestLayout title="Nueva contraseña">
        <Head title="Nueva contraseña" />
        <form class="space-y-4" @submit.prevent="submit">
            <UiField label="Correo" for="email" :error="form.errors.email">
                <UiInput id="email" v-model="form.email" type="email" required autocomplete="username" />
            </UiField>
            <UiField label="Contraseña nueva" for="password" :error="form.errors.password">
                <UiInput id="password" v-model="form.password" type="password" required autofocus autocomplete="new-password" />
            </UiField>
            <UiField label="Repite la contraseña" for="password_confirmation" :error="form.errors.password_confirmation">
                <UiInput id="password_confirmation" v-model="form.password_confirmation" type="password" required autocomplete="new-password" />
            </UiField>
            <UiButton type="submit" variant="primary" block :loading="form.processing">Guardar contraseña</UiButton>
        </form>
    </GuestLayout>
</template>
