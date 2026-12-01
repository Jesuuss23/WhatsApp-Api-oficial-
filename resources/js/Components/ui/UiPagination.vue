<script setup>
import { Link } from '@inertiajs/vue3';
/** Paginación de Laravel (paginator->links). */
defineProps({ links: { type: Array, default: () => [] }, meta: { type: String, default: null } });
const label = (l) => l.replace('&laquo; Previous', '‹').replace('Next &raquo;', '›').replace('&laquo;', '‹').replace('&raquo;', '›');
</script>

<template>
    <nav v-if="links.length > 3" class="flex flex-wrap items-center justify-between gap-3 px-1 py-3 text-sm" aria-label="Paginación">
        <span v-if="meta" class="text-xs text-fg-subtle">{{ meta }}</span>
        <div class="ml-auto flex flex-wrap gap-1">
            <template v-for="(l, i) in links" :key="i">
                <Link
                    v-if="l.url"
                    :href="l.url"
                    preserve-scroll
                    :class="['inline-flex h-8 min-w-[2rem] items-center justify-center rounded-lg px-2 text-sm', l.active ? 'bg-primary text-primary-fg' : 'text-fg-muted hover:bg-subtle']"
                    v-html="label(l.label)"
                />
                <span v-else class="inline-flex h-8 min-w-[2rem] items-center justify-center px-2 text-fg-subtle/60" v-html="label(l.label)" />
            </template>
        </div>
    </nav>
</template>
