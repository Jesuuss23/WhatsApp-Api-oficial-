<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import { AlertTriangle, ChevronDown, FlaskConical, MessageSquare, ScrollText, Wrench } from 'lucide-vue-next';
import { PageHeader, UiBadge, UiCard, UiEmpty, UiPagination } from '@/Components/ui';

const props = defineProps({
    turns: Object,
    filter: String,
    spend: Object,
});
const usd = (n, d = 2) => 'US$ ' + Number(n || 0).toFixed(d);

const filters = {
    all: 'Todos',
    live: 'Clientes reales',
    simulation: 'Simulador',
    errors: 'Con error',
};

const open = ref(null);
const toggle = (id) => (open.value = open.value === id ? null : id);
const pretty = (value) => JSON.stringify(value, null, 2);
</script>

<template>
    <AuthenticatedLayout title="Registro de la IA">
        <PageHeader title="Registro de la IA" description="Cada respuesta: qué vio, qué herramientas usó, qué respondió y cuánto costó." />

        <div v-if="spend" class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-xl border border-line bg-surface p-3 shadow-card">
                <p class="text-2xs text-fg-subtle">Gasto de hoy</p>
                <p class="font-semibold tabular-nums text-fg">{{ usd(spend.today, 4) }}</p>
            </div>
            <div class="rounded-xl border border-line bg-surface p-3 shadow-card">
                <p class="text-2xs text-fg-subtle">Gasto del mes</p>
                <p class="font-semibold tabular-nums text-fg">{{ usd(spend.month) }}<span v-if="spend.budget" class="text-xs font-normal text-fg-subtle"> de {{ usd(spend.budget, 0) }}</span></p>
            </div>
            <div class="rounded-xl border border-line bg-surface p-3 shadow-card">
                <p class="text-2xs text-fg-subtle">Promedio por respuesta (hoy)</p>
                <p class="font-semibold tabular-nums text-fg">{{ spend.avg_turn !== null ? usd(spend.avg_turn, 4) : '—' }}</p>
            </div>
            <div class="rounded-xl border border-line bg-surface p-3 shadow-card">
                <p class="text-2xs text-fg-subtle">Leído de caché (mes)</p>
                <p class="font-semibold tabular-nums text-fg">{{ spend.cache_hit !== null ? spend.cache_hit + '%' : '—' }}</p>
            </div>
        </div>

        <div class="mb-3 flex gap-1 overflow-x-auto scrollbar-none">
            <Link
                v-for="(label, key) in filters"
                :key="key"
                :href="route('ai-turns.index', { filter: key })"
                preserve-scroll
                :class="['whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium', filter === key ? 'bg-primary text-primary-fg' : 'text-fg-muted hover:bg-subtle']"
            >{{ label }}</Link>
        </div>

        <UiCard :padded="false">
            <UiEmpty v-if="!turns.data.length" :icon="ScrollText" title="Todavía no hay registros" />
            <ul v-else class="divide-y divide-line">
                <li v-for="t in turns.data" :key="t.id" class="text-sm">
                    <button
                        type="button"
                        :aria-expanded="open === t.id"
                        class="flex w-full flex-col gap-1 px-4 py-3 text-left hover:bg-subtle sm:flex-row sm:items-center sm:gap-4"
                        @click="toggle(t.id)"
                    >
                        <span class="w-32 shrink-0 text-xs text-fg-subtle">{{ t.created_at }}</span>
                        <span class="flex w-40 shrink-0 items-center gap-1.5 truncate font-medium text-fg">
                            <template v-if="t.is_simulation"><FlaskConical class="h-3.5 w-3.5 text-accent" /> Simulador</template>
                            <template v-else-if="t.contact">{{ t.contact }}</template>
                            <template v-else>Automatización</template>
                        </span>
                        <span :class="['flex min-w-0 flex-1 items-center gap-1.5 truncate', t.status === 'error' ? 'text-danger' : 'text-fg-muted']">
                            <AlertTriangle v-if="t.status === 'error'" class="h-3.5 w-3.5 shrink-0" />
                            <span class="truncate">{{ t.status === 'error' ? t.error : (t.reply || '(sin texto)') }}</span>
                        </span>
                        <span class="flex shrink-0 items-center gap-2 text-xs tabular-nums text-fg-subtle">
                            <span v-if="t.tool_calls?.length" class="inline-flex items-center gap-0.5"><Wrench class="h-3 w-3" />{{ t.tool_calls.length }}</span>
                            <span>US$ {{ Number(t.cost).toFixed(5) }}</span>
                            <span>{{ (t.duration_ms / 1000).toFixed(1) }} s</span>
                            <ChevronDown :class="['h-4 w-4 transition', open === t.id && 'rotate-180']" />
                        </span>
                    </button>

                    <div v-if="open === t.id" class="space-y-3 bg-subtle/40 px-4 pb-4 pt-2">
                        <div class="flex flex-wrap items-center gap-2 text-xs text-fg-subtle">
                            <UiBadge size="xs">{{ t.provider }} · {{ t.model }}</UiBadge>
                            <span>{{ t.input_tokens }} tokens de entrada · {{ t.output_tokens }} de salida<template v-if="t.cache_read_tokens || t.cache_write_tokens"> · {{ t.cache_read_tokens }} leídos de caché · {{ t.cache_write_tokens }} guardados en caché</template></span>
                            <Link v-if="t.conversation_id" :href="route('chat.show', t.conversation_id)" class="ui-link inline-flex items-center gap-1"><MessageSquare class="h-3 w-3" /> Abrir chat</Link>
                        </div>

                        <div v-if="t.reply" class="whitespace-pre-wrap rounded-lg border border-success/25 bg-success-soft/50 p-3 text-fg">{{ t.reply }}</div>

                        <div v-if="t.tool_calls?.length" class="space-y-2">
                            <p class="ui-label">Herramientas</p>
                            <div v-for="(call, i) in t.tool_calls" :key="i" class="rounded-lg border border-line bg-surface p-3">
                                <p class="font-mono text-xs font-semibold text-fg">{{ call.name }}</p>
                                <div class="mt-2 grid gap-2 md:grid-cols-2">
                                    <pre class="overflow-x-auto rounded-md bg-subtle p-2 font-mono text-2xs text-fg-muted">{{ pretty(call.arguments) }}</pre>
                                    <pre :class="['overflow-x-auto rounded-md bg-subtle p-2 font-mono text-2xs', call.result?.error ? 'text-danger' : 'text-fg-muted']">{{ pretty(call.result) }}</pre>
                                </div>
                            </div>
                        </div>

                        <details class="group">
                            <summary class="cursor-pointer text-sm font-medium text-fg">Lo que vio la IA ({{ t.input?.length || 0 }} mensajes)</summary>
                            <div class="mt-2 space-y-1.5">
                                <div v-for="(m, i) in t.input" :key="i" :class="['max-w-[85%] rounded-lg px-3 py-2', m.role === 'user' ? 'bg-bubble-in' : 'ml-auto bg-bubble-out']">
                                    <span class="text-2xs font-semibold uppercase text-fg-subtle">{{ m.role === 'user' ? 'Cliente' : 'Negocio' }}</span>
                                    <span v-if="m.images" class="text-2xs text-fg-subtle"> · {{ m.images }}</span>
                                    <p class="whitespace-pre-wrap text-fg">{{ m.content }}</p>
                                </div>
                            </div>
                        </details>
                    </div>
                </li>
            </ul>
        </UiCard>
        <UiPagination :links="turns.links" />
    </AuthenticatedLayout>
</template>
