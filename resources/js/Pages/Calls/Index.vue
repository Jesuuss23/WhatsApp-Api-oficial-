<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { dial, phone } from '@/lib/phone/store';
import { reactive, ref } from 'vue';
import {
    Clock, CircleDot, FileText, MessageSquare, Voicemail, Phone, PhoneCall, PhoneIncoming, PhoneMissed, PhoneOff, PhoneOutgoing, Search, Settings2, Timer, Wallet,
} from 'lucide-vue-next';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiInput, UiModal, UiPagination, UiSelect, UiStat, UiTable } from '@/Components/ui';

const props = defineProps({
    calls: Object,
    filters: Object,
    outcomes: Object,
    numbers: Array,
    stats: Object,
    canManage: Boolean,
});

const f = reactive({
    q: props.filters.q || '',
    number: props.filters.number || '',
    from: props.filters.from || '',
    to: props.filters.to || '',
});

function apply(extra = {}) {
    const query = { outcome: props.filters.outcome, ...f, ...extra };
    Object.keys(query).forEach((k) => (query[k] === '' || query[k] === null || query[k] === 'all') && delete query[k]);
    router.get(route('calls.index'), query, { preserveState: true, preserveScroll: true, replace: true });
}

const page = usePage();
const detail = ref(null);
const canCall = (c) => page.props.telephony?.browser && /^\+?\d{7,15}$/.test(c.customer || '');
const tabs = [{ key: 'all', label: 'Todas' }, ...Object.entries(props.outcomes).map(([key, label]) => ({ key, label }))];

const look = {
    answered: { tone: 'success', icon: PhoneIncoming, label: 'Atendida' },
    missed: { tone: 'danger', icon: PhoneMissed, label: 'Perdida' },
    voicemail: { tone: 'warning', icon: Voicemail, label: 'Buzón de voz' },
    busy: { tone: 'warning', icon: PhoneOff, label: 'Ocupado' },
    failed: { tone: 'danger', icon: PhoneOff, label: 'Fallida' },
    in_progress: { tone: 'info', icon: PhoneCall, label: 'En curso' },
};
const toneClass = {
    success: 'bg-success-soft text-success',
    danger: 'bg-danger-soft text-danger',
    warning: 'bg-warning-soft text-warning',
    info: 'bg-info-soft text-info',
};
const lookOf = (c) => look[c.outcome] || look.in_progress;
const iconOf = (c) => (c.direction === 'outbound' ? PhoneOutgoing : lookOf(c).icon);

function secs(s) {
    s = Number(s || 0);
    if (!s) return '—';
    const m = Math.floor(s / 60);
    return m ? `${m}:${String(s % 60).padStart(2, '0')} min` : `${s} s`;
}

const numberOptions = [{ value: '', label: 'Todos los números' }, ...props.numbers.map((n) => ({ value: n.id, label: n.friendly_name ? `${n.friendly_name} · ${n.phone_number}` : n.phone_number }))];
</script>

<template>
    <AuthenticatedLayout title="Llamadas">
        <PageHeader title="Llamadas" description="Historial de llamadas de tus números, ligado a cada cliente.">
            <UiBadge v-if="stats.live" tone="info" dot>{{ stats.live }} en curso</UiBadge>
            <UiButton v-if="canManage" :icon="Settings2" :href="route('settings.telephony.edit')">Telefonía</UiButton>
        </PageHeader>

        <div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <UiStat label="Llamadas de hoy" :value="stats.today" :icon="Phone" :hint="`${stats.month} en el mes`" />
            <UiStat label="Perdidas hoy" :value="stats.missed_today" :icon="PhoneMissed" tone="danger"
                :hint="stats.missed_today ? (stats.voicemail_today ? `${stats.voicemail_today} dejaron mensaje de voz` : 'Devuélvelas o escríbeles por WhatsApp') : 'Ninguna, bien'"
                :href="route('calls.index', { outcome: 'missed' })" />
            <UiStat label="Atendidas en el mes" :value="stats.answer_rate === null ? '—' : stats.answer_rate + '%'" :icon="Timer" tone="success"
                :hint="stats.avg_talk ? `Conversación promedio ${secs(stats.avg_talk)}` : null" />
            <UiStat label="Costo del mes" :value="`${stats.currency} ${Number(stats.cost_month).toFixed(2)}`" :icon="Wallet" tone="accent" :hint="`Cobrado en tu cuenta de ${stats.provider_name}`" />
        </div>

        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <div class="flex gap-1 overflow-x-auto scrollbar-none">
                <button
                    v-for="t in tabs"
                    :key="t.key"
                    type="button"
                    :class="['whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium', filters.outcome === t.key ? 'bg-primary text-primary-fg' : 'text-fg-muted hover:bg-subtle']"
                    @click="apply({ outcome: t.key })"
                >{{ t.label }}</button>
            </div>
            <form class="flex flex-wrap items-center gap-2" @submit.prevent="apply()">
                <UiInput v-model="f.q" :icon="Search" size="sm" placeholder="Número o nombre" class="w-44" />
                <UiSelect v-if="numbers.length > 1" v-model="f.number" :options="numberOptions" size="sm" @update:model-value="apply()" />
                <UiInput v-model="f.from" type="date" size="sm" class="w-36" @change="apply()" />
                <UiInput v-model="f.to" type="date" size="sm" class="w-36" @change="apply()" />
            </form>
        </div>

        <UiCard :padded="false">
            <UiEmpty v-if="!calls.data.length" :icon="PhoneCall" title="Todavía no hay llamadas aquí"
                description="Cuando alguien llame a uno de tus números conectados, aparecerá en esta lista." />
            <UiTable v-else min-width="760px">
                <thead>
                    <tr>
                        <th>Cliente</th>
                        <th>Resultado</th>
                        <th>Número</th>
                        <th class="text-right">Duración</th>
                        <th class="text-right">Costo</th>
                        <th class="text-right">Fecha</th>
                        <th v-if="page.props.telephony?.browser" class="w-12"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="c in calls.data" :key="c.id">
                        <td>
                            <div class="flex items-center gap-3">
                                <span :class="['inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full', toneClass[lookOf(c).tone]]">
                                    <component :is="iconOf(c)" class="h-4 w-4" />
                                </span>
                                <span class="min-w-0">
                                    <span class="block truncate font-medium text-fg">{{ c.contact_name || c.customer }}</span>
                                    <span class="flex flex-wrap items-center gap-x-2 text-xs text-fg-subtle">
                                        <span v-if="c.contact_name" class="font-mono">{{ c.customer }}</span>
                                        <span v-if="c.city">{{ c.city }}</span>
                                        <Link v-if="c.conversation_id" :href="route('chat.show', c.conversation_id)" class="ui-link inline-flex items-center gap-1"><MessageSquare class="h-3 w-3" /> Chat</Link>
                                    </span>
                                </span>
                            </div>
                        </td>
                        <td>
                            <UiBadge :tone="lookOf(c).tone" dot>{{ lookOf(c).label }}</UiBadge>
                            <p v-if="c.answered_by" class="mt-1 text-xs text-fg-subtle">por {{ c.answered_by }}</p>
                            <audio v-if="c.voicemail" :src="c.voicemail" controls preload="none" class="mt-2 h-8 w-56 max-w-full" />
                            <button v-if="c.recording || c.recording_pending || c.transcript" type="button" class="ui-link mt-1 flex items-center gap-1 text-xs" @click="detail = c">
                                <CircleDot v-if="c.recording || c.recording_pending" class="h-3 w-3 text-danger" /><FileText v-else class="h-3 w-3" />
                                {{ c.recording ? 'Escuchar grabación' : (c.recording_pending ? 'Grabación descargándose' : 'Ver transcripción') }}
                            </button>
                            <p v-else-if="c.recording_hidden" class="mt-1 text-xs text-fg-subtle">Grabada (sin permiso para escucharla)</p>
                            <p v-else-if="c.voicemail_pending" class="mt-1 text-xs text-fg-subtle">Mensaje de {{ secs(c.voicemail_duration) }}, descargando…</p>
                        </td>
                        <td class="text-fg-muted">{{ c.line }}</td>
                        <td class="whitespace-nowrap text-right tabular-nums">
                            <span class="text-fg">{{ secs(c.talk_seconds || c.duration) }}</span>
                            <p v-if="c.talk_seconds && c.duration > c.talk_seconds" class="text-xs text-fg-subtle"><Clock class="inline h-3 w-3" /> {{ secs(c.duration) }} total</p>
                        </td>
                        <td class="whitespace-nowrap text-right tabular-nums text-fg-muted">
                            {{ c.price !== null ? `${c.price_unit || ''} ${Number(c.price).toFixed(4)}` : (c.outcome === 'in_progress' ? '—' : 'calculando') }}
                        </td>
                        <td class="whitespace-nowrap text-right">
                            <span class="block text-fg">{{ c.day }}</span>
                            <span class="block text-xs text-fg-subtle">{{ c.time }}</span>
                        </td>
                        <td v-if="page.props.telephony?.browser" class="text-right">
                            <UiButton v-if="canCall(c)" size="xs" variant="soft" icon-only :icon="Phone" :disabled="phone.status !== 'ready'"
                                title="Devolver la llamada" @click="dial(c.customer, { contactId: c.contact_id, name: c.contact_name })" />
                        </td>
                    </tr>
                </tbody>
            </UiTable>
        </UiCard>
        <UiPagination :links="calls.links" />

        <UiModal :show="!!detail" :title="detail ? (detail.contact_name || detail.customer) : ''" :description="detail ? `${detail.started_at} · ${detail.line}` : ''" size="lg" @close="detail = null">
            <div v-if="detail" class="space-y-4">
                <div v-if="detail.recording" class="rounded-xl bg-subtle/60 p-3">
                    <p class="mb-2 flex items-center gap-1.5 text-xs font-medium text-fg-muted"><CircleDot class="h-3.5 w-3.5 text-danger" /> Grabación · {{ secs(detail.recording_duration) }}</p>
                    <audio :src="detail.recording" controls preload="metadata" class="w-full" />
                </div>
                <p v-else-if="detail.recording_pending" class="text-sm text-fg-muted">La grabación se está descargando; vuelve en unos minutos.</p>
                <div v-if="detail.summary" class="rounded-xl border border-primary/20 bg-primary-soft/40 p-3">
                    <p class="mb-1 text-xs font-semibold text-primary">Resumen</p>
                    <p class="whitespace-pre-line text-sm text-fg">{{ detail.summary }}</p>
                </div>
                <div v-if="detail.transcript">
                    <p class="mb-1 text-xs font-semibold text-fg-muted">Transcripción</p>
                    <p class="max-h-80 overflow-y-auto whitespace-pre-line rounded-xl border border-line p-3 text-sm leading-relaxed text-fg">{{ detail.transcript }}</p>
                </div>
            </div>
        </UiModal>
    </AuthenticatedLayout>
</template>
