<script setup>
import { AlertCircle, Check, CheckCheck, Clock3 } from 'lucide-vue-next';
/** Estado de un mensaje saliente, al estilo WhatsApp. */
defineProps({ status: { type: String, default: 'sent' } });
const titles = { pending: 'Enviando…', sent: 'Enviado', delivered: 'Entregado', read: 'Leído', failed: 'No se envió' };
</script>

<template>
    <span class="inline-flex items-center align-middle" :title="titles[status] ?? status" :aria-label="titles[status] ?? status">
        <Clock3 v-if="status === 'pending'" class="h-3.5 w-3.5 opacity-70" />
        <Check v-else-if="status === 'sent'" class="h-3.5 w-3.5 opacity-80" />
        <CheckCheck v-else-if="status === 'delivered'" class="h-3.5 w-3.5 opacity-80" />
        <CheckCheck v-else-if="status === 'read'" class="h-3.5 w-3.5 text-info" />
        <AlertCircle v-else-if="status === 'failed'" class="h-3.5 w-3.5 text-danger" />
    </span>
</template>
