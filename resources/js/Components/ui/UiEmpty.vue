<script setup>
import { Inbox } from 'lucide-vue-next';
defineProps({
    icon: { type: [Object, Function], default: () => Inbox },
    title: { type: String, required: true },
    description: { type: String, default: null },
    compact: { type: Boolean, default: false },
});
</script>

<template>
    <div :class="['flex flex-col items-center justify-center text-center', compact ? 'px-4 py-8' : 'px-6 py-14']">
        <span class="mb-3 inline-flex h-11 w-11 items-center justify-center rounded-xl bg-subtle text-fg-subtle">
            <component :is="icon" class="h-5 w-5" />
        </span>
        <h3 class="text-sm font-semibold text-fg">{{ title }}</h3>
        <p v-if="description" class="mt-1 max-w-sm text-sm text-fg-subtle">{{ description }}</p>
        <div v-if="$slots.default" class="mt-4"><slot /></div>
    </div>
</template>
