<script setup>
import { Link } from '@inertiajs/vue3';
import { Star } from 'lucide-vue-next';

/** Una entrada del menú lateral. En modo riel (`rail`) solo muestra el ícono. */
defineProps({
    item: { type: Object, required: true },
    active: { type: Boolean, default: false },
    rail: { type: Boolean, default: false },
    badge: { type: [Number, String], default: null },
    pinned: { type: Boolean, default: false },
    pinnable: { type: Boolean, default: true },
    hint: { type: String, default: null },
});
defineEmits(['pin']);
</script>

<template>
    <div class="group/link relative">
        <Link
            :href="route(item.route)"
            :title="rail ? item.label : undefined"
            :aria-current="active ? 'page' : undefined"
            :class="[
                'relative flex items-center gap-3 rounded-lg px-2.5 py-2 text-sm transition-colors',
                active ? 'bg-sidebar-active font-medium text-white' : 'text-sidebar-muted hover:bg-sidebar-active/60 hover:text-sidebar-fg',
                !rail && pinnable && 'pr-8',
            ]"
        >
            <span v-if="active" class="absolute inset-y-1.5 left-0 w-0.5 rounded-full bg-primary" />
            <component :is="item.icon" class="h-[18px] w-[18px] shrink-0" />
            <span v-if="!rail" class="min-w-0 flex-1">
                <span class="block truncate">{{ item.label }}</span>
                <span v-if="hint" class="block truncate text-2xs text-sidebar-muted/80">{{ hint }}</span>
            </span>
            <span
                v-if="badge"
                :class="[
                    'rounded-full bg-primary text-2xs font-semibold text-primary-fg tabular-nums',
                    rail ? 'absolute right-1 top-1 h-2 w-2 p-0 text-[0]' : 'px-1.5 py-px',
                ]"
            >{{ badge }}</span>
        </Link>
        <button
            v-if="!rail && pinnable"
            type="button"
            :class="[
                'absolute right-1.5 top-1/2 -translate-y-1/2 rounded p-1 transition-opacity hover:bg-sidebar-active hover:text-sidebar-fg focus:opacity-100',
                pinned ? 'text-amber-400 opacity-100' : 'text-sidebar-muted opacity-0 group-hover/link:opacity-100',
                badge && !pinned && 'hidden',
            ]"
            :aria-label="pinned ? 'Quitar de fijados' : 'Fijar arriba'"
            :title="pinned ? 'Quitar de fijados' : 'Fijar arriba'"
            @click.prevent.stop="$emit('pin', item)"
        >
            <Star class="h-3.5 w-3.5" :fill="pinned ? 'currentColor' : 'none'" />
        </button>
    </div>
</template>
