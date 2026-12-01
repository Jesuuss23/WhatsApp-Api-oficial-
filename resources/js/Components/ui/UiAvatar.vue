<script setup>
import { computed } from 'vue';

const props = defineProps({
    name: { type: String, default: '' },
    size: { type: String, default: 'md' }, // xs | sm | md | lg
    status: { type: String, default: null }, // online | busy
});

// Color estable por nombre (mismo cliente, mismo color).
const palette = ['#0e7490', '#047857', '#7c3aed', '#b45309', '#be123c', '#1d4ed8', '#4d7c0f', '#c2410c', '#0f766e', '#a21caf'];
const color = computed(() => {
    let h = 0;
    for (const ch of props.name || '?') h = (h * 31 + ch.charCodeAt(0)) >>> 0;
    return palette[h % palette.length];
});
const initials = computed(() => {
    const parts = (props.name || '?').replace(/[^\p{L}\p{N}\s]/gu, '').trim().split(/\s+/);
    return ((parts[0]?.[0] ?? '?') + (parts[1]?.[0] ?? '')).toUpperCase();
});
const sizes = { xs: 'h-6 w-6 text-2xs', sm: 'h-8 w-8 text-xs', md: 'h-10 w-10 text-sm', lg: 'h-14 w-14 text-lg' };
</script>

<template>
    <span class="relative inline-flex shrink-0">
        <span :class="['inline-flex items-center justify-center rounded-full font-semibold text-white', sizes[size]]" :style="{ backgroundColor: color }" aria-hidden="true">
            {{ initials }}
        </span>
        <span v-if="status" :class="['absolute -bottom-0.5 -right-0.5 h-3 w-3 rounded-full ring-2 ring-surface', status === 'online' ? 'bg-success' : 'bg-warning']" />
    </span>
</template>
