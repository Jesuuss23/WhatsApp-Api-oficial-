<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ShieldCheck } from 'lucide-vue-next';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { UiAlert, UiButton, UiField, UiInput } from '@/Components/ui';

defineProps({ qr: String, secret: String, required: Boolean });

const form = useForm({ code: '' });
const submit = () => form.post(route('two-factor.confirm'), { onFinish: () => form.reset() });
</script>

<template>
    <GuestLayout title="Activa la verificación en dos pasos" description="Protege tu cuenta con un código del celular además de la contraseña.">
        <Head title="Verificación en dos pasos" />
        <UiAlert v-if="required" tone="info" class="mb-4">Tu rol tiene acceso a llaves y datos sensibles, así que este paso es obligatorio.</UiAlert>
        <ol class="mb-4 space-y-1 text-sm text-fg-muted">
            <li>1. Instala Google Authenticator, Microsoft Authenticator o similar.</li>
            <li>2. Escanea este código con la app.</li>
            <li>3. Escribe el código de 6 dígitos que aparece.</li>
        </ol>
        <div class="mb-4 flex flex-col items-center gap-2">
            <div class="rounded-xl border border-line bg-white p-3" v-html="qr" />
            <p class="text-xs text-fg-subtle">¿No puedes escanear? Escribe esta clave:</p>
            <code class="select-all rounded-md bg-subtle px-2 py-1 text-xs tracking-wider text-fg">{{ secret }}</code>
        </div>
        <form class="space-y-4" @submit.prevent="submit">
            <UiField label="Código de la app" for="code" :error="form.errors.code">
                <UiInput id="code" v-model="form.code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123 456" class="text-center tracking-[0.3em]" autofocus required />
            </UiField>
            <UiButton type="submit" variant="primary" size="lg" block :icon="ShieldCheck" :loading="form.processing">Activar</UiButton>
        </form>
        <div class="mt-4 text-center text-xs">
            <Link v-if="required" :href="route('logout')" method="post" as="button" class="text-fg-subtle hover:underline">Cerrar sesión</Link>
            <Link v-else :href="route('profile.edit')" class="text-fg-subtle hover:underline">Ahora no</Link>
        </div>
    </GuestLayout>
</template>
