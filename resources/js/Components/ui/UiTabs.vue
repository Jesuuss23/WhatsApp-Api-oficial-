<script setup>
/** Control segmentado / pestañas. options: [{ value, label, icon?, count? }] */
const model = defineModel({ type: [String, Number, null], default: null });
defineProps({
    options: { type: Array, required: true },
    variant: { type: String, default: 'segmented' }, // segmented | underline
    size: { type: String, default: 'md' },
});
</script>

<template>
    <div
        role="tablist"
        :class="variant === 'underline' ? 'flex gap-4 overflow-x-auto border-b border-line scrollbar-none' : 'inline-flex max-w-full gap-0.5 overflow-x-auto rounded-lg bg-subtle p-0.5 scrollbar-none'"
    >
        <button
            v-for="o in options"
            :key="String(o.value)"
            type="button"
            role="tab"
            :aria-selected="model === o.value"
            :class="[
                'inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap font-medium transition-colors',
                size === 'sm' ? 'text-xs' : 'text-sm',
                variant === 'underline'
                    ? ['-mb-px border-b-2 px-0.5 pb-2.5 pt-1', model === o.value ? 'border-primary text-fg' : 'border-transparent text-fg-subtle hover:text-fg']
                    : ['rounded-md', size === 'sm' ? 'px-2 py-1' : 'px-3 py-1.5', model === o.value ? 'bg-surface text-fg shadow-sm' : 'text-fg-muted hover:text-fg'],
            ]"
            @click="model = o.value"
        >
            <component :is="o.icon" v-if="o.icon" class="h-4 w-4" />
            {{ o.label }}
            <span v-if="o.count" class="rounded-full bg-primary/15 px-1.5 text-2xs font-semibold text-primary">{{ o.count }}</span>
        </button>
    </div>
</template>
