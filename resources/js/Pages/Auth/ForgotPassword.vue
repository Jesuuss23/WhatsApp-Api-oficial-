<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Mail } from 'lucide-vue-next';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { UiAlert, UiButton, UiField, UiInput } from '@/Components/ui';

defineProps({ status: String });
const form = useForm({ email: '' });
const submit = () => form.post(route('password.email'));
</script>

<template>
    <GuestLayout title="Recuperar contraseña" description="Escribe tu correo o tu correo de respaldo y te enviaremos un enlace para crear una contraseña nueva.">
        <Head title="Recuperar contraseña" />
        <UiAlert v-if="status" tone="success" class="mb-4">{{ status }}</UiAlert>
        <form class="space-y-4" @submit.prevent="submit">
            <UiField label="Correo" for="email" :error="form.errors.email">
                <UiInput id="email" v-model="form.email" :icon="Mail" type="email" required autofocus autocomplete="username" />
            </UiField>
            <UiButton type="submit" variant="primary" block :loading="form.processing">Enviar enlace</UiButton>
            <Link :href="route('login')" class="block text-center text-xs font-medium text-fg-subtle hover:text-fg">Volver a iniciar sesión</Link>
        </form>
    </GuestLayout>
</template>
