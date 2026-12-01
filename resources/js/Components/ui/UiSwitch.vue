<script setup>
const model = defineModel({ type: Boolean, default: false });
defineProps({
    label: { type: String, default: null },
    description: { type: String, default: null },
    disabled: { type: Boolean, default: false },
    size: { type: String, default: 'md' },
});
</script>

<template>
    <label :class="['inline-flex items-center gap-3', disabled ? 'cursor-not-allowed opacity-60' : 'cursor-pointer']">
        <button
            type="button"
            role="switch"
            :aria-checked="model"
            :disabled="disabled"
            :class="[
                'relative inline-flex shrink-0 items-center rounded-full transition-colors',
                size === 'sm' ? 'h-4 w-7' : 'h-5 w-9',
                model ? 'bg-primary' : 'bg-line-strong',
            ]"
            @click="model = !model"
        >
            <span
                :class="[
                    'inline-block rounded-full bg-white shadow transition-transform',
                    size === 'sm' ? 'h-3 w-3' : 'h-4 w-4',
                    model ? (size === 'sm' ? 'translate-x-3.5' : 'translate-x-[1.125rem]') : 'translate-x-0.5',
                ]"
            />
        </button>
        <span v-if="label || description" class="min-w-0">
            <span class="block text-sm text-fg">{{ label }}</span>
            <span v-if="description" class="block text-xs text-fg-subtle">{{ description }}</span>
        </span>
    </label>
</template>
