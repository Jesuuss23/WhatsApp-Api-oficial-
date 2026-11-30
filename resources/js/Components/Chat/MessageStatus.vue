<script setup>
/**
 * Indicador de estado de un mensaje saliente, al estilo WhatsApp.
 */
defineProps({
    status: { type: String, default: 'sent' },
});
</script>

<template>
    <span class="inline-flex items-center align-middle" :title="{
        pending: 'Enviando…',
        sent: 'Enviado',
        delivered: 'Entregado',
        read: 'Leído',
        failed: 'No se envió',
    }[status] ?? status">
        <!-- Reloj: en cola -->
        <svg v-if="status === 'pending'" class="h-3.5 w-3.5 opacity-80" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5">
            <circle cx="8" cy="8" r="6" />
            <path d="M8 5v3.2l2 1.3" stroke-linecap="round" />
        </svg>
        <!-- Un check: enviado -->
        <svg v-else-if="status === 'sent'" class="h-3.5 w-4 opacity-90" viewBox="0 0 16 12" fill="none" stroke="currentColor" stroke-width="1.6">
            <path d="M2 6.5l3.5 3.5L14 1.5" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        <!-- Doble check: entregado / leído (azul) -->
        <svg v-else-if="status === 'delivered' || status === 'read'" class="h-3.5 w-5" :class="status === 'read' ? 'text-sky-300' : 'opacity-90'" viewBox="0 0 20 12" fill="none" stroke="currentColor" stroke-width="1.6">
            <path d="M1.5 6.5L5 10l8.5-8.5" stroke-linecap="round" stroke-linejoin="round" />
            <path d="M8.5 9.5l.5.5 8.5-8.5" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        <!-- Fallido -->
        <svg v-else-if="status === 'failed'" class="h-3.5 w-3.5 text-red-300" viewBox="0 0 16 16" fill="currentColor">
            <path d="M8 1a7 7 0 100 14A7 7 0 008 1zm-.75 3.5h1.5v5h-1.5v-5zm0 6.25h1.5v1.5h-1.5v-1.5z" />
        </svg>
    </span>
</template>
