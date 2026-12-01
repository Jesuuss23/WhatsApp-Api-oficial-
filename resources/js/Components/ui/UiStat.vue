<script setup>
defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], required: true },
    hint: { type: String, default: null },
    icon: { type: [Object, Function], default: null },
    tone: { type: String, default: 'primary' },
    href: { type: String, default: null },
});
const tones = {
    primary: 'bg-primary-soft text-primary',
    success: 'bg-success-soft text-success',
    warning: 'bg-warning-soft text-warning',
    danger: 'bg-danger-soft text-danger',
    info: 'bg-info-soft text-info',
    accent: 'bg-accent-soft text-accent',
};
</script>

<template>
    <component :is="href ? 'a' : 'div'" :href="href" :class="['block rounded-xl border border-line bg-surface p-4 shadow-card', href && 'transition-colors hover:border-line-strong']">
        <div class="flex items-start justify-between gap-3">
            <p class="text-xs font-medium text-fg-subtle">{{ label }}</p>
            <span v-if="icon" :class="['inline-flex h-8 w-8 items-center justify-center rounded-lg', tones[tone]]">
                <component :is="icon" class="h-4 w-4" />
            </span>
        </div>
        <p class="mt-1 text-2xl font-semibold tracking-tight text-fg tabular-nums">{{ value }}</p>
        <p v-if="hint" class="mt-1 text-xs text-fg-subtle">{{ hint }}</p>
        <slot />
    </component>
</template>
