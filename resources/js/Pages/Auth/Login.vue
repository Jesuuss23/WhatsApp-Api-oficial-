<script setup>
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Fingerprint, Lock, Mail } from 'lucide-vue-next';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { UiAlert, UiButton, UiCheckbox, UiField, UiInput } from '@/Components/ui';
import { passkeyMessage } from '@/passkeyErrors';

defineProps({ canResetPassword: Boolean, status: String, googleEnabled: Boolean });

const form = useForm({ email: '', password: '', remember: false });
const submit = () => form.post(route('login'), { onFinish: () => form.reset('password') });

// Llave de acceso: huella, Face ID, Windows Hello o llave física. No pide el código del celular.
const passkey = usePasskeyVerify({
    autofill: true,
    remember: () => form.remember,
    onSuccess: (response) => { window.location.href = response.redirect || route('dashboard'); },
});
const passkeyError = computed(() => passkeyMessage(passkey.errorInstance.value, 'No se pudo entrar con la llave de acceso.'));
</script>

<template>
    <GuestLayout title="Iniciar sesión" description="Entra con tu correo y contraseña.">
        <Head title="Iniciar sesión" />
        <UiAlert v-if="status" tone="success" class="mb-4">{{ status }}</UiAlert>
        <form class="space-y-4" @submit.prevent="submit">
            <UiField label="Correo" for="email" :error="form.errors.email">
                <UiInput id="email" v-model="form.email" :icon="Mail" type="email" required autofocus autocomplete="username webauthn" />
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

        <div v-if="passkey.isSupported.value || googleEnabled" class="mt-5 space-y-2">
            <div class="flex items-center gap-3 text-xs text-fg-subtle"><span class="h-px flex-1 bg-line" />o<span class="h-px flex-1 bg-line" /></div>
            <UiButton v-if="passkey.isSupported.value" size="lg" block :icon="Fingerprint" :loading="passkey.isLoading.value" @click="passkey.verify">Entrar con llave de acceso</UiButton>
            <UiButton v-if="googleEnabled" size="lg" block :href="route('google.redirect')" external>
                <svg viewBox="0 0 24 24" class="h-4 w-4" aria-hidden="true"><path fill="#4285F4" d="M23.5 12.3c0-.8-.1-1.6-.2-2.3H12v4.5h6.5a5.6 5.6 0 0 1-2.4 3.6v3h3.9c2.3-2.1 3.5-5.2 3.5-8.8z" /><path fill="#34A853" d="M12 24c3.2 0 6-1.1 8-2.9l-3.9-3c-1.1.7-2.5 1.2-4.1 1.2-3.1 0-5.8-2.1-6.7-5H1.3v3.1A12 12 0 0 0 12 24z" /><path fill="#FBBC05" d="M5.3 14.3a7.2 7.2 0 0 1 0-4.6V6.6h-4a12 12 0 0 0 0 10.8l4-3.1z" /><path fill="#EA4335" d="M12 4.8c1.8 0 3.3.6 4.6 1.8l3.4-3.4A12 12 0 0 0 1.3 6.6l4 3.1c.9-2.9 3.6-4.9 6.7-4.9z" /></svg>
                Entrar con Google
            </UiButton>
            <p v-if="passkeyError" class="text-xs text-danger">{{ passkeyError }}</p>
        </div>
    </GuestLayout>
</template>
