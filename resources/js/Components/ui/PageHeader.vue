<script setup>
import { Link } from '@inertiajs/vue3';
import { ChevronLeft } from 'lucide-vue-next';
defineProps({
    title: { type: String, required: true },
    description: { type: String, default: null },
    back: { type: String, default: null },
});
</script>

<template>
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="min-w-0">
            <Link v-if="back" :href="back" class="mb-1 inline-flex items-center gap-1 text-xs font-medium text-fg-subtle hover:text-fg">
                <ChevronLeft class="h-3.5 w-3.5" /> Volver
            </Link>
            <h1 class="text-xl font-semibold tracking-tight text-fg">{{ title }}</h1>
            <p v-if="description" class="mt-1 max-w-2xl text-sm text-fg-subtle">{{ description }}</p>
            <slot name="meta" />
        </div>
        <div v-if="$slots.default" class="flex flex-wrap items-center gap-2">
            <slot />
        </div>
    </div>
</template>
