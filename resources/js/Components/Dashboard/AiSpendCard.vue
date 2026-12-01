<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import { Link } from '@inertiajs/vue3';
import { CirclePause, Coins } from 'lucide-vue-next';
import { UiBadge, UiCard } from '@/Components/ui';

const props = defineProps({ initial: { type: Object, required: true } });

const data = ref(props.initial);
const usd = (n, d = 2) => 'US$ ' + Number(n || 0).toFixed(d);
const tone = computed(() => {
    const p = data.value.percent;
    if (p === null || p === undefined) return 'bg-accent';
    return p >= 100 ? 'bg-danger' : p >= data.value.alert_percent ? 'bg-warning' : 'bg-success';
});

let timer = null;
async function refresh() {
    if (document.hidden) return;
    try {
        const { data: fresh } = await axios.get(route('dashboard.ai-spend'));
        data.value = fresh;
    } catch {
        // Sin conexión: se mantiene el último dato.
    }
}
onMounted(() => (timer = setInterval(refresh, 15000)));
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <UiCard title="Gasto de la IA" :description="`Se actualiza solo · ${data.updated_at}`">
        <template #actions>
            <UiBadge v-if="data.paused" tone="danger" size="xs"><CirclePause class="mr-1 h-3 w-3" />Pausada por tope</UiBadge>
            <Link :href="route('ai-turns.index')" class="text-xs font-medium text-accent hover:underline">Ver por turno</Link>
        </template>

        <div class="flex items-end justify-between gap-4">
            <div>
                <p class="text-xs text-fg-subtle">Este mes</p>
                <p class="text-2xl font-semibold tabular-nums text-fg">
                    {{ usd(data.month) }}<span v-if="data.budget" class="text-sm font-normal text-fg-subtle"> de {{ usd(data.budget, 0) }}</span>
                </p>
            </div>
            <Coins class="h-6 w-6 text-fg-subtle" />
        </div>

        <div v-if="data.budget" class="mt-3">
            <div class="h-2 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="data.percent" aria-valuemin="0" aria-valuemax="100">
                <div class="h-full rounded-full transition-all" :class="tone" :style="{ width: Math.min(100, data.percent) + '%' }" />
            </div>
            <p class="mt-1 text-2xs text-fg-subtle">{{ data.percent }}% del tope · aviso al {{ data.alert_percent }}% · al ritmo actual cerraría en {{ usd(data.projected) }}</p>
        </div>
        <p v-else class="mt-2 text-2xs text-fg-subtle">
            Sin tope mensual. <Link :href="route('ai-settings.index')" class="text-accent hover:underline">Configurar tope</Link>
        </p>

        <dl class="mt-4 grid grid-cols-2 gap-3 border-t border-line pt-3 text-sm sm:grid-cols-4">
            <div>
                <dt class="text-2xs text-fg-subtle">Hoy</dt>
                <dd class="font-semibold tabular-nums text-fg">{{ usd(data.today, 3) }}</dd>
            </div>
            <div>
                <dt class="text-2xs text-fg-subtle">Por respuesta (hoy)</dt>
                <dd class="font-semibold tabular-nums text-fg">{{ data.avg_turn !== null ? usd(data.avg_turn, 4) : '—' }}</dd>
            </div>
            <div>
                <dt class="text-2xs text-fg-subtle">Por venta (mes)</dt>
                <dd class="font-semibold tabular-nums text-fg">{{ data.cost_per_sale !== null ? usd(data.cost_per_sale, 3) : '—' }}</dd>
            </div>
            <div>
                <dt class="text-2xs text-fg-subtle">Leído de caché</dt>
                <dd class="font-semibold tabular-nums text-fg">{{ data.cache_hit !== null ? data.cache_hit + '%' : '—' }}</dd>
            </div>
        </dl>
    </UiCard>
</template>
