<script setup>
import { computed, reactive, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { AlertTriangle, Bot, CalendarRange, Clock, MessageSquare, MessagesSquare, NotebookText, Play, ShoppingBag, UserRound, UsersRound } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiPagination, UiSelect, UiStat, UiSwitch, UiTable, UiTabs } from '@/Components/ui';
import { money, relative } from '@/lib/format';

/** Reportes → Resúmenes diarios: un resumen por chat y día, el desempeño de cada operador y los informes semanales y mensuales. */
const props = defineProps({
    filters: { type: Object, required: true },
    kpis: { type: Object, required: true },
    rows: { type: Object, required: true },
    operators: { type: Array, default: () => [] },
    periods: { type: Array, default: () => [] },
    agents: { type: Array, default: () => [] },
    sentiments: { type: Object, required: true },
    outcomes: { type: Object, required: true },
    canManage: { type: Boolean, default: false },
    settings: { type: Object, required: true },
});

const tab = ref('day');
const tabs = computed(() => [
    { value: 'day', label: 'Día' },
    { value: 'operators', label: 'Operadores' },
    { value: 'periods', label: 'Semanas y meses' },
    ...(props.canManage ? [{ value: 'settings', label: 'Ajustes' }] : []),
]);

const f = reactive({
    date: props.filters.date,
    user_id: props.filters.user_id ?? '',
    sentiment: props.filters.sentiment ?? '',
    outcome: props.filters.outcome ?? '',
    human: props.filters.human ?? '',
    from: props.filters.from,
    to: props.filters.to,
});

function apply() {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v !== null));
    router.get(route('reports.summaries.index'), query, { preserveState: true, preserveScroll: true });
}

const agentOptions = computed(() => [{ value: '', label: 'Todos los operadores' }, ...props.agents.map((a) => ({ value: a.id, label: a.name }))]);
const sentimentOptions = computed(() => [{ value: '', label: 'Cualquier sentimiento' }, ...Object.entries(props.sentiments).map(([value, label]) => ({ value, label }))]);
const outcomeOptions = computed(() => [{ value: '', label: 'Cualquier resultado' }, ...Object.entries(props.outcomes).map(([value, label]) => ({ value, label }))]);
const humanOptions = [{ value: '', label: 'Con y sin asesor' }, { value: '1', label: 'Intervino un asesor' }, { value: '0', label: 'Sin asesor' }];

function mins(seconds) {
    if (seconds === null || seconds === undefined) return '—';
    if (seconds < 60) return `${seconds} s`;
    if (seconds < 3600) return `${Math.round(seconds / 60)} min`;
    return `${(seconds / 3600).toFixed(1)} h`;
}

const sentimentTone = { positivo: 'success', neutral: 'neutral', negativo: 'danger' };
const outcomeTone = { venta: 'success', resuelto: 'success', pendiente: 'warning', reclamo: 'danger', consulta: 'neutral', sin_respuesta: 'warning' };
const aiLabel = { pending: 'Pendiente de resumen', off: 'Resumen con IA apagado', error: 'La IA no pudo resumirlo', budget: 'Pausado por el tope de gasto de la IA' };

const form = useForm({
    summaries_enabled: props.settings.summaries_enabled,
    period_summaries_enabled: props.settings.period_summaries_enabled,
    summary_model: props.settings.summary_model ?? '',
    assistant_model: props.settings.assistant_model ?? '',
    assistant_name: props.settings.assistant_name ?? 'Jesy',
    chats_per_request: props.settings.chats_per_request,
});
const modelOptions = computed(() => [{ value: '', label: `El mismo de Ajustes de IA (${props.settings.main_model})` }, ...props.settings.model_options]);
function save() {
    form.transform((d) => ({ ...d, summary_model: d.summary_model || null, assistant_model: d.assistant_model || null })).put(route('reports.summaries.settings'), { preserveScroll: true });
}

const running = ref(false);
function runDay() {
    running.value = true;
    router.post(route('reports.summaries.run'), { date: f.date }, { preserveScroll: true, onFinish: () => (running.value = false) });
}
</script>

<template>
    <AuthenticatedLayout title="Resúmenes diarios">
        <PageHeader title="Resúmenes diarios" description="Qué se habló cada día en los chats de la línea oficial, quién atendió y cómo le fue a cada operador.">
            <UiBadge v-if="settings.last_run_at" tone="neutral">Último cálculo {{ relative(settings.last_run_at) }}</UiBadge>
            <UiButton v-if="canManage" :icon="Play" :loading="running" @click="runDay">Calcular este día</UiButton>
        </PageHeader>

        <UiAlert v-if="!settings.summaries_enabled" tone="info" class="mb-4">
            Las métricas se calculan cada noche sin costo. El resumen con IA de cada chat está apagado<span v-if="canManage">: actívalo en «Ajustes»</span>.
        </UiAlert>
        <UiAlert v-if="settings.last_error" tone="danger" title="El último cálculo falló" class="mb-4">{{ settings.last_error }}</UiAlert>

        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <UiTabs v-model="tab" :options="tabs" />
            <div v-if="tab === 'day'" class="flex items-center gap-2">
                <UiInput v-model="f.date" type="date" size="sm" class="w-40" aria-label="Día" @change="apply()" />
            </div>
            <div v-else-if="tab === 'operators'" class="flex items-center gap-2">
                <UiInput v-model="f.from" type="date" size="sm" class="w-36" aria-label="Desde" @change="apply()" />
                <UiInput v-model="f.to" type="date" size="sm" class="w-36" aria-label="Hasta" @change="apply()" />
            </div>
        </div>

        <!-- Día -->
        <template v-if="tab === 'day'">
            <div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <UiStat label="Chats con actividad" :value="kpis.chats" :icon="MessagesSquare" :hint="`${kpis.with_human} con asesor · ${kpis.only_ai} solo con IA`" />
                <UiStat label="Primera respuesta de un asesor" :value="mins(kpis.first_response_avg)" :icon="Clock" tone="accent" hint="Promedio del día" />
                <UiStat label="Sin responder al cierre" :value="kpis.unanswered" :icon="AlertTriangle" tone="danger" :hint="kpis.negative ? `${kpis.negative} con cliente molesto` : 'Ningún cliente molesto'" />
                <UiStat label="Pedidos del día" :value="kpis.orders" :icon="ShoppingBag" tone="success" :hint="money(kpis.sales, 0)" />
            </div>

            <div v-if="kpis.top_reasons.length" class="mb-4 flex flex-wrap items-center gap-2 text-sm">
                <span class="text-fg-subtle">Motivos más frecuentes:</span>
                <UiBadge v-for="r in kpis.top_reasons" :key="r.reason" tone="neutral">{{ r.reason }} · {{ r.total }}</UiBadge>
            </div>

            <div class="mb-3 flex flex-wrap gap-2">
                <UiSelect v-model="f.user_id" :options="agentOptions" size="sm" @update:model-value="apply()" />
                <UiSelect v-model="f.human" :options="humanOptions" size="sm" @update:model-value="apply()" />
                <UiSelect v-model="f.sentiment" :options="sentimentOptions" size="sm" @update:model-value="apply()" />
                <UiSelect v-model="f.outcome" :options="outcomeOptions" size="sm" @update:model-value="apply()" />
            </div>

            <UiCard :padded="false">
                <UiEmpty v-if="!rows.data.length" :icon="NotebookText" title="No hay resúmenes para este día"
                    description="Se calculan cada noche a las 00:15 con los chats que tuvieron mensajes ese día." />
                <ul v-else class="divide-y divide-line">
                    <li v-for="r in rows.data" :key="r.id" class="px-5 py-4">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium text-fg">
                                    {{ r.contact }}
                                    <span v-if="r.topic" class="font-normal text-fg-muted">· {{ r.topic }}</span>
                                </p>
                                <p class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-fg-subtle">
                                    <span class="inline-flex items-center gap-1"><UserRound class="h-3 w-3" /> {{ r.agent || 'Sin asesor' }}</span>
                                    <span>{{ r.customer_messages }} del cliente · {{ r.agent_messages }} del asesor · {{ r.ai_messages }} de la IA</span>
                                    <span v-if="r.first_response_seconds !== null">Respondió en {{ mins(r.first_response_seconds) }}</span>
                                    <span v-if="r.orders_created">{{ r.orders_created }} pedido(s) · {{ money(r.orders_amount, 0) }}</span>
                                    <Link :href="route('chat.show', r.conversation_id)" class="ui-link inline-flex items-center gap-1"><MessageSquare class="h-3 w-3" /> Ver chat</Link>
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-1.5">
                                <UiBadge v-if="r.unanswered" tone="warning">Sin responder</UiBadge>
                                <UiBadge v-if="r.human_intervened" tone="info">Intervino asesor</UiBadge>
                                <UiBadge v-else-if="r.ai_messages" tone="neutral"><Bot class="mr-1 h-3 w-3" /> Solo IA</UiBadge>
                                <UiBadge v-if="r.outcome" :tone="outcomeTone[r.outcome] || 'neutral'">{{ outcomes[r.outcome] || r.outcome }}</UiBadge>
                                <UiBadge v-if="r.sentiment" :tone="sentimentTone[r.sentiment] || 'neutral'">{{ sentiments[r.sentiment] || r.sentiment }}</UiBadge>
                            </div>
                        </div>
                        <p v-if="r.summary" class="mt-2 text-sm text-fg">{{ r.summary }}</p>
                        <p v-else class="mt-2 text-xs italic text-fg-subtle">{{ aiLabel[r.ai_status] || 'Sin resumen' }}</p>
                    </li>
                </ul>
            </UiCard>
            <UiPagination :links="rows.links" />
        </template>

        <!-- Operadores -->
        <UiCard v-else-if="tab === 'operators'" :padded="false">
            <UiEmpty v-if="!operators.length" :icon="UsersRound" title="Sin datos en este rango" description="Elige otras fechas o espera al cálculo de esta noche." />
            <UiTable v-else min-width="860px">
                <thead>
                    <tr>
                        <th>Operador</th>
                        <th class="text-right">Chats</th>
                        <th class="text-right">Mensajes</th>
                        <th class="text-right">1.ª respuesta</th>
                        <th class="text-right">Sin responder</th>
                        <th class="text-right">Pedidos</th>
                        <th class="text-right">Ventas</th>
                        <th class="text-right">Llamadas</th>
                        <th>Clientes</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="o in operators" :key="o.user_id">
                        <td class="font-medium text-fg">{{ o.name }} <span class="block text-xs font-normal text-fg-subtle">{{ o.days_worked }} día(s)</span></td>
                        <td class="text-right tabular-nums">{{ o.chats_attended }}</td>
                        <td class="text-right tabular-nums">{{ o.messages_sent }}</td>
                        <td class="text-right tabular-nums" :title="`Mediana ${mins(o.first_response_median)}`">{{ mins(o.first_response_avg) }}</td>
                        <td class="text-right tabular-nums" :class="o.unanswered_chats ? 'text-danger' : ''">{{ o.unanswered_chats }}</td>
                        <td class="text-right tabular-nums">{{ o.orders_closed }}</td>
                        <td class="text-right tabular-nums">{{ money(o.sales_amount, 0) }}</td>
                        <td class="text-right tabular-nums">{{ o.calls_answered }}<span v-if="o.call_minutes" class="text-xs text-fg-subtle"> · {{ o.call_minutes }} min</span></td>
                        <td class="whitespace-nowrap text-xs">
                            <span class="text-success">{{ o.positive }} 🙂</span> · <span class="text-fg-muted">{{ o.neutral }} 😐</span> · <span class="text-danger">{{ o.negative }} 🙁</span>
                        </td>
                    </tr>
                </tbody>
            </UiTable>
        </UiCard>

        <!-- Semanas y meses -->
        <div v-else-if="tab === 'periods'" class="space-y-3">
            <div class="flex">
                <UiSelect v-model="f.user_id" :options="agentOptions" size="sm" @update:model-value="apply()" />
            </div>
            <UiEmpty v-if="!periods.length" :icon="CalendarRange" title="Todavía no hay informes"
                description="El informe semanal sale cada lunes y el mensual el día 1, a partir de los resúmenes diarios." />
            <UiCard v-for="p in periods" :key="p.id" :title="`${p.period === 'week' ? 'Semana' : 'Mes'} del ${p.period_start} al ${p.period_end} · ${p.who}`">
                <div class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-fg-muted">
                    <span>{{ p.metrics?.chats ?? 0 }} chats</span>
                    <span>{{ p.metrics?.with_human ?? 0 }} con asesor</span>
                    <span>{{ p.metrics?.unanswered ?? 0 }} sin responder</span>
                    <span>1.ª respuesta {{ mins(p.metrics?.first_response_avg) }}</span>
                    <span>{{ p.metrics?.orders_closed ?? 0 }} pedidos · {{ money(p.metrics?.sales_amount ?? 0, 0) }}</span>
                </div>
                <div v-if="p.top_reasons && Object.keys(p.top_reasons).length" class="mb-3 flex flex-wrap gap-1.5">
                    <UiBadge v-for="(n, reason) in p.top_reasons" :key="reason" tone="neutral">{{ reason }} · {{ n }}</UiBadge>
                </div>
                <p v-if="p.summary" class="whitespace-pre-line text-sm text-fg">{{ p.summary }}</p>
                <p v-else class="text-xs italic text-fg-subtle">{{ aiLabel[p.ai_status] || 'Sin informe de la IA (solo métricas).' }}</p>
            </UiCard>
        </div>

        <!-- Ajustes -->
        <UiCard v-else-if="tab === 'settings'" title="Resumen con IA" description="Las métricas siempre se calculan gratis. La IA solo escribe el tema, el sentimiento y el resumen de los chats con conversación real.">
            <form class="max-w-xl space-y-4" @submit.prevent="save">
                <UiAlert v-if="!settings.has_ai" tone="warning">Primero configura el proveedor y la llave en Ajustes de IA.</UiAlert>
                <UiSwitch v-model="form.summaries_enabled" label="Resumir cada chat con IA" description="Cada noche, solo los chats que tuvieron mensajes ese día. Los saludos sueltos y los envíos sin respuesta no se mandan a la IA." />
                <UiSwitch v-model="form.period_summaries_enabled" label="Informes semanales y mensuales" description="El lunes, la semana de cada operador y del equipo; el día 1, el mes armado con las semanas." />
                <UiField label="Modelo para resumir" hint="Un modelo económico basta para resumir y cuesta mucho menos.">
                    <UiSelect v-model="form.summary_model" :options="modelOptions" />
                </UiField>
                <UiField label="Chats por llamada a la IA" hint="Más chats por llamada ahorran instrucciones repetidas. Entre 6 y 10 va bien." :error="form.errors.chats_per_request">
                    <UiInput v-model.number="form.chats_per_request" type="number" min="1" max="20" class="w-28" />
                </UiField>
                <UiField label="Modelo del asistente de Auditoría" hint="Responde preguntas con herramientas: conviene un modelo más capaz que el de los resúmenes.">
                    <UiSelect v-model="form.assistant_model" :options="modelOptions" />
                </UiField>
                <UiField label="Nombre del asistente" hint="En la sala de voz se le llama diciendo «Oye» y este nombre." :error="form.errors.assistant_name">
                    <UiInput v-model="form.assistant_name" maxlength="30" class="w-48" />
                </UiField>
                <p class="text-xs text-fg-subtle">Gasto del asistente este mes: US$ {{ Number(settings.assistant_month_cost).toFixed(4) }}.</p>
                <p class="text-xs text-fg-subtle">Gasto de resúmenes este mes: US$ {{ Number(settings.month_cost).toFixed(4) }}. Cuenta dentro del tope de gasto de la IA.</p>
                <UiButton type="submit" variant="primary" :loading="form.processing">Guardar</UiButton>
            </form>
        </UiCard>
    </AuthenticatedLayout>
</template>
