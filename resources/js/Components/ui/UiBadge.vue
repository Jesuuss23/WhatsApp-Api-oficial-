<script setup>
defineProps({
    tone: { type: String, default: 'neutral' }, // neutral | primary | success | warning | danger | info | accent
    dot: { type: Boolean, default: false },
    icon: { type: [Object, Function], default: null },
    size: { type: String, default: 'sm' },
});
const tones = {
    neutral: 'bg-subtle text-fg-muted ring-line',
    primary: 'bg-primary-soft text-primary ring-primary/20',
    success: 'bg-success-soft text-success ring-success/20',
    warning: 'bg-warning-soft text-warning ring-warning/20',
    danger: 'bg-danger-soft text-danger ring-danger/20',
    info: 'bg-info-soft text-info ring-info/20',
    accent: 'bg-accent-soft text-accent ring-accent/20',
};
</script>

<template>
    <span
        :class="[
            'inline-flex items-center gap-1 whitespace-nowrap rounded-md font-medium ring-1 ring-inset',
            size === 'xs' ? 'px-1.5 py-0 text-2xs' : 'px-2 py-0.5 text-xs',
            tones[tone] ?? tones.neutral,
        ]"
    >
        <span v-if="dot" class="h-1.5 w-1.5 rounded-full bg-current" />
        <component :is="icon" v-if="icon" class="h-3 w-3" />
        <slot />
    </span>
</template>
