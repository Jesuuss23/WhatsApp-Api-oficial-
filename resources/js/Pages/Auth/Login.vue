<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Lock, Mail } from 'lucide-vue-next';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { UiAlert, UiButton, UiCheckbox, UiField, UiInput } from '@/Components/ui';

defineProps({ canResetPassword: Boolean, status: String });

const form = useForm({ email: '', password: '', remember: false });
const submit = () => form.post(route('login'), { onFinish: () => form.reset('password') });
</script>

<template>
    <GuestLayout title="Iniciar sesión" description="Entra con tu correo y contraseña.">
        <Head title="Iniciar sesión" />
        <UiAlert v-if="status" tone="success" class="mb-4">{{ status }}</UiAlert>
        <form class="space-y-4" @submit.prevent="submit">
            <UiField label="Correo" for="email" :error="form.errors.email">
                <UiInput id="email" v-model="form.email" :icon="Mail" type="email" required autofocus autocomplete="username" />
            </UiField>
            <UiField label="Contraseña" for="password" :error="form.errors.password">
                <template #aside>
                    <Link v-if="canResetPassword" :href="route('password.request')" class="text-xs font-medium text-primary hover:underline">¿La olvidaste?</Link>
                </template>
                <UiInput id="password" v-model="form.password" :icon="Lock" type="password" required autocomplete="current-password" />
            </UiField>
            <UiCheckbox v-model="form.remember" label="Mantener la sesión iniciada" />
            <UiButton type="submit" variant="primary" size="lg" block :loading="form.processing">Entrar</UiButton>
        </form>
    </GuestLayout>
</template>
