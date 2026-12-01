<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
const props = defineProps({
    href: { type: String, default: null },
    method: { type: String, default: null },
    icon: { type: [Object, Function], default: null },
    danger: { type: Boolean, default: false },
    active: { type: Boolean, default: false },
});
const tag = computed(() => (props.href ? Link : 'button'));
</script>

<template>
    <component
        :is="tag"
        :href="href || undefined"
        :method="method || undefined"
        :as="href && method ? 'button' : undefined"
        type="button"
        :class="[
            'flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-sm transition-colors',
            danger ? 'text-danger hover:bg-danger-soft' : active ? 'bg-subtle text-fg' : 'text-fg-muted hover:bg-subtle hover:text-fg',
        ]"
    >
        <component :is="icon" v-if="icon" class="h-4 w-4 shrink-0" />
        <span class="min-w-0 flex-1 truncate"><slot /></span>
        <slot name="trailing" />
    </component>
</template>
