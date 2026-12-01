<script setup>
import { usePage } from '@inertiajs/vue3';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
defineProps({ title: { type: String, default: null }, description: { type: String, default: null } });
const page = usePage();
</script>

<template>
    <div class="flex min-h-[100dvh] flex-col items-center justify-center bg-canvas px-4 py-10">
        <div class="mb-6 flex items-center gap-2.5">
            <ApplicationLogo class="h-10 w-10" />
            <span class="text-lg font-semibold tracking-tight text-fg">{{ page.props.appName || 'WhatsApp CRM' }}</span>
        </div>
        <div class="w-full max-w-sm rounded-2xl border border-line bg-surface p-6 shadow-card sm:p-8">
            <h1 v-if="title" class="text-lg font-semibold text-fg">{{ title }}</h1>
            <p v-if="description" class="mt-1 text-sm text-fg-subtle">{{ description }}</p>
            <div :class="title || description ? 'mt-6' : ''"><slot /></div>
        </div>
        <p class="mt-6 text-xs text-fg-subtle">Acceso solo para el equipo. Las cuentas las crea un administrador.</p>
    </div>
</template>
