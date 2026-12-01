<script setup>
import { Image } from 'lucide-vue-next';

/** Cómo verá el cliente el mensaje en WhatsApp (aproximado). */
defineProps({
    header: { type: String, default: null },
    media: { type: String, default: null },
    body: { type: String, default: '' },
    footer: { type: String, default: null },
    buttons: { type: Array, default: () => [] },
    label: { type: String, default: 'Así lo verá el cliente' },
});
</script>

<template>
    <div class="rounded-xl bg-bubble-chat p-3">
        <p class="mb-2 text-2xs font-medium uppercase tracking-wide text-fg-subtle">{{ label }}</p>
        <div class="max-w-sm rounded-lg rounded-tl-none bg-bubble-out p-2 text-sm leading-snug text-fg shadow-sm">
            <div v-if="media" class="mb-2 flex h-24 items-center justify-center gap-2 rounded-md bg-fg/5 text-xs text-fg-muted">
                <Image class="h-4 w-4" /> {{ media }}
            </div>
            <p v-if="header" class="mb-1 font-semibold">{{ header }}</p>
            <p class="whitespace-pre-wrap break-words">{{ body }}</p>
            <p v-if="footer" class="mt-1 text-xs text-fg-subtle">{{ footer }}</p>
            <div v-if="buttons.length" class="-mx-2 -mb-2 mt-2 divide-y divide-line border-t border-line">
                <p v-for="b in buttons" :key="b" class="py-2 text-center text-sm font-medium text-info">{{ b }}</p>
            </div>
        </div>
    </div>
</template>
