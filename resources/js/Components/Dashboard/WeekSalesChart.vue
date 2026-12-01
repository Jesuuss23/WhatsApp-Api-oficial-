<script setup>
import { computed, ref } from 'vue';
import { money } from '@/lib/format';

/** Ventas de los últimos 7 días: una serie, barras finas con tooltip y tabla accesible. */
const props = defineProps({ days: { type: Array, required: true } });
const hover = ref(null);
const max = computed(() => Math.max(...props.days.map((d) => d.total), 1));
const ticks = computed(() => [max.value, max.value / 2, 0]);
</script>

<template>
    <div>
        <div class="relative flex h-44 gap-3">
            <div class="flex w-14 shrink-0 flex-col justify-between pb-6 text-right text-2xs tabular-nums text-fg-subtle" aria-hidden="true">
                <span v-for="(t, i) in ticks" :key="i">{{ money(t, 0) }}</span>
            </div>
            <div class="relative flex-1">
                <div class="pointer-events-none absolute inset-x-0 top-0 bottom-6 flex flex-col justify-between" aria-hidden="true">
                    <div v-for="i in 3" :key="i" class="border-t border-line/70" />
                </div>
                <div class="absolute inset-0 flex items-end gap-[2px]" aria-hidden="true">
                    <div
                        v-for="(d, i) in days"
                        :key="d.date"
                        class="group relative flex h-full flex-1 flex-col items-center justify-end"
                        @mouseenter="hover = i"
                        @mouseleave="hover = null"
                    >
                        <div class="flex h-full w-full items-end justify-center pb-6">
                            <div
                                :class="['w-full max-w-[2.5rem] rounded-t transition-colors', hover === i ? 'bg-primary-hover' : 'bg-primary', !d.total && 'bg-line']"
                                :style="{ height: d.total ? Math.max((d.total / max) * 100, 3) + '%' : '2px' }"
                            />
                        </div>
                        <span :class="['absolute bottom-0 text-2xs', i === days.length - 1 ? 'font-semibold text-fg' : 'text-fg-subtle']">{{ i === days.length - 1 ? 'Hoy' : d.label }}</span>
                        <div v-if="hover === i" class="absolute bottom-full z-10 mb-1 whitespace-nowrap rounded-lg border border-line bg-surface px-2.5 py-1.5 text-xs shadow-pop" :style="{ bottom: `calc(${(d.total / max) * 100}% - 1.5rem + 8px)` }">
                            <p class="font-semibold text-fg tabular-nums">{{ money(d.total) }}</p>
                            <p class="text-fg-subtle">{{ d.orders }} pedido(s) · {{ d.label }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <table class="sr-only">
            <caption>Ventas por día, últimos 7 días</caption>
            <thead><tr><th>Día</th><th>Pedidos</th><th>Ventas</th></tr></thead>
            <tbody><tr v-for="d in days" :key="d.date"><td>{{ d.date }}</td><td>{{ d.orders }}</td><td>{{ money(d.total) }}</td></tr></tbody>
        </table>
    </div>
</template>
