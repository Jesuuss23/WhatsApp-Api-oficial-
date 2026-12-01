<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import { Coffee, Moon, Play } from 'lucide-vue-next';

/** Si el asesor recibe chats automáticos ahora, y botón para pausar o volver. */
const props = defineProps({ status: { type: Object, required: true } });
const state = ref({ ...props.status });
watch(() => props.status, (v) => (state.value = { ...v }));
const busy = ref(false);

const receiving = computed(() => state.value.reason === null);
const label = computed(() => {
    const s = state.value;
    if (receiving.value) return `Recibiendo chats · ${s.load}/${s.max ?? '∞'}`;
    if (s.paused) return 'En pausa';
    if (s.reason === 'Fuera de turno') return s.today ? `Fuera de turno · hoy ${s.today}` : 'Hoy no tienes turno';
    if (s.reason === 'Llegó a su tope') return `Tope alcanzado · ${s.load}/${s.max}`;
    return 'Sin horario de chats';
});
const dot = computed(() => (receiving.value ? 'bg-success' : state.value.paused || state.value.reason === 'Llegó a su tope' ? 'bg-warning' : 'bg-fg-subtle'));

async function toggle() {
    busy.value = true;
    try {
        const { data } = await axios.post(route('chat.availability'), { paused: !state.value.paused }, { headers: { Accept: 'application/json' } });
        state.value = data.status;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div v-if="state.active" class="flex items-center gap-1.5 rounded-full border border-line bg-surface py-0.5 pl-2.5 pr-0.5 text-xs">
        <span :class="['h-2 w-2 shrink-0 rounded-full', dot]" aria-hidden="true" />
        <span class="whitespace-nowrap text-fg-muted">{{ label }}</span>
        <button
            v-if="state.on_shift || state.paused"
            type="button"
            :disabled="busy"
            class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-medium text-fg hover:bg-subtle disabled:opacity-50"
            @click="toggle"
        >
            <component :is="state.paused ? Play : Coffee" class="h-3.5 w-3.5" />
            {{ state.paused ? 'Volver' : 'Pausar' }}
        </button>
        <Moon v-else class="mr-1.5 h-3.5 w-3.5 text-fg-subtle" aria-hidden="true" />
    </div>
</template>
