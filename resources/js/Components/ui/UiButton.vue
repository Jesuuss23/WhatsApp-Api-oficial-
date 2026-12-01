<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Loader2 } from 'lucide-vue-next';

const props = defineProps({
    variant: { type: String, default: 'secondary' }, // primary | secondary | ghost | danger | soft | danger-soft
    size: { type: String, default: 'md' }, // xs | sm | md | lg
    href: { type: String, default: null },
    method: { type: String, default: null },
    external: { type: Boolean, default: false },
    type: { type: String, default: 'button' },
    icon: { type: [Object, Function], default: null },
    iconRight: { type: [Object, Function], default: null },
    iconOnly: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    block: { type: Boolean, default: false },
});

const variants = {
    primary: 'bg-primary text-primary-fg hover:bg-primary-hover shadow-sm',
    secondary: 'bg-surface text-fg border border-line hover:bg-subtle shadow-sm',
    ghost: 'text-fg-muted hover:bg-subtle hover:text-fg',
    soft: 'bg-primary-soft text-primary hover:bg-primary/15',
    danger: 'bg-danger text-danger-fg hover:opacity-90 shadow-sm',
    'danger-soft': 'text-danger hover:bg-danger-soft',
};

const sizes = {
    xs: 'h-7 px-2 text-xs gap-1 rounded-md',
    sm: 'h-8 px-3 text-sm gap-1.5 rounded-lg',
    md: 'h-9 px-3.5 text-sm gap-2 rounded-lg',
    lg: 'h-11 px-5 text-base gap-2 rounded-xl',
};
const iconSizes = { xs: 'h-7 w-7 rounded-md', sm: 'h-8 w-8 rounded-lg', md: 'h-9 w-9 rounded-lg', lg: 'h-11 w-11 rounded-xl' };
const glyph = { xs: 'h-3.5 w-3.5', sm: 'h-4 w-4', md: 'h-4 w-4', lg: 'h-5 w-5' };

const classes = computed(() => [
    'inline-flex shrink-0 items-center justify-center font-medium whitespace-nowrap transition-colors select-none',
    'disabled:pointer-events-none disabled:opacity-50',
    variants[props.variant] ?? variants.secondary,
    props.iconOnly ? iconSizes[props.size] : sizes[props.size],
    props.block && 'w-full',
]);

const tag = computed(() => (props.href ? (props.external ? 'a' : Link) : 'button'));
</script>

<template>
    <component
        :is="tag"
        :href="href || undefined"
        :method="href && !external ? method || undefined : undefined"
        :as="href && method && method !== 'get' ? 'button' : undefined"
        :type="href ? undefined : type"
        :disabled="disabled || loading || undefined"
        :class="classes"
    >
        <Loader2 v-if="loading" :class="[glyph[size], 'animate-spin']" aria-hidden="true" />
        <component :is="icon" v-else-if="icon" :class="glyph[size]" aria-hidden="true" />
        <slot />
        <component :is="iconRight" v-if="iconRight" :class="glyph[size]" aria-hidden="true" />
    </component>
</template>
