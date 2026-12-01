<script setup>
defineProps({
    title: { type: String, default: null },
    description: { type: String, default: null },
    padded: { type: Boolean, default: true },
    flush: { type: Boolean, default: false }, // sin padding en el cuerpo (tablas, listas)
});
</script>

<template>
    <section class="rounded-xl border border-line bg-surface shadow-card">
        <header v-if="title || $slots.header || $slots.actions" class="flex flex-wrap items-start justify-between gap-3 border-b border-line px-5 py-4">
            <slot name="header">
                <div class="min-w-0">
                    <h2 class="text-sm font-semibold text-fg">{{ title }}</h2>
                    <p v-if="description" class="mt-0.5 text-xs text-fg-subtle">{{ description }}</p>
                </div>
            </slot>
            <div v-if="$slots.actions" class="flex items-center gap-2">
                <slot name="actions" />
            </div>
        </header>
        <div :class="flush ? '' : padded ? 'p-5' : ''">
            <slot />
        </div>
        <footer v-if="$slots.footer" class="flex flex-wrap items-center justify-end gap-2 border-t border-line bg-subtle/40 px-5 py-3 rounded-b-xl">
            <slot name="footer" />
        </footer>
    </section>
</template>
