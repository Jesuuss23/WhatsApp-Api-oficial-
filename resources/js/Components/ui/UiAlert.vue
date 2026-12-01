<script setup>
import { AlertTriangle, CheckCircle2, Info, XCircle } from 'lucide-vue-next';
defineProps({ tone: { type: String, default: 'info' }, title: { type: String, default: null } });
const tones = {
    info: ['bg-info-soft text-info border-info/25', Info],
    success: ['bg-success-soft text-success border-success/25', CheckCircle2],
    warning: ['bg-warning-soft text-warning border-warning/25', AlertTriangle],
    danger: ['bg-danger-soft text-danger border-danger/25', XCircle],
};
</script>

<template>
    <div :class="['flex gap-3 rounded-xl border px-4 py-3 text-sm', tones[tone][0]]" role="status">
        <component :is="tones[tone][1]" class="mt-0.5 h-4 w-4 shrink-0" />
        <div class="min-w-0 flex-1">
            <p v-if="title" class="font-semibold">{{ title }}</p>
            <div class="text-fg-muted [&_a]:font-medium [&_a]:underline"><slot /></div>
        </div>
        <div v-if="$slots.actions" class="shrink-0"><slot name="actions" /></div>
    </div>
</template>
