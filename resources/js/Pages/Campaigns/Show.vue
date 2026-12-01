<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { CalendarClock, CheckCheck, MessageCircle, Pause, Pencil, Play, Send, ShoppingBag, Trash2, UserX, XCircle } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiPagination, UiTable, UiTabs } from '@/Components/ui';
import WhatsAppPreview from '@/Components/Messaging/WhatsAppPreview.vue';
import { money } from '@/lib/format';
import { pct, statusTone } from '@/Components/Messaging/campaign';

const props = defineProps({
    campaign: Object,
    template: Object,
    preview: String,
    stats: Object,
    recipients: Object,
    filter: String,
    tags: Object,
    problem: String,
});

const statusLabel = { draft: 'Borrador', scheduled: 'Programada', sending: 'Enviando', paused: 'Pausada', completed: 'Terminada', cancelled: 'Cancelada' };

const funnel = computed(() => [
    { label: 'Clientes', value: props.stats.total },
    { label: 'Enviados', value: props.stats.sent },
    { label: 'Entregados', value: props.stats.delivered },
    { label: 'Leídos', value: props.stats.read },
    { label: 'Respondieron', value: props.stats.replied },
    { label: 'Compraron', value: props.stats.orders },
]);
const max = computed(() => Math.max(1, props.stats.total));

const segment = computed(() => {
    const f = props.campaign.filters || {};
    const parts = [];
    if (f.tags_any?.length) parts.push('con ' + f.tags_any.map((id) => props.tags[id] || '#' + id).join(' o '));
    if (f.tags_none?.length) parts.push('sin ' + f.tags_none.map((id) => props.tags[id] || '#' + id).join(' ni '));
    if (f.purchase === 'never') parts.push('que nunca compraron');
    if (f.purchase === 'recent') parts.push(`que compraron en los últimos ${f.purchase_days} días`);
    if (f.purchase === 'lapsed') parts.push(`que no compran hace ${f.purchase_days} días o más`);
    if (f.active_days) parts.push(`que escribieron en los últimos ${f.active_days} días`);
    return parts.length ? 'Clientes ' + parts.join(', ') + '.' : 'Todos los clientes que aceptan promociones.';
});

const showSchedule = ref(false);
const launchForm = useForm({ mode: 'now', scheduled_at: '' });
function sendNow() {
    if (!confirm('Se enviará la campaña a todos los clientes del segmento. ¿Continuar?')) return;
    launchForm.mode = 'now';
    launchForm.post(route('campaigns.launch', props.campaign.id), { preserveScroll: true });
}
function schedule() {
    launchForm.mode = 'schedule';
    launchForm.post(route('campaigns.launch', props.campaign.id), { preserveScroll: true, onSuccess: () => (showSchedule.value = false) });
}
const act = (name, ask) => {
    if (ask && !confirm(ask)) return;
    router.post(route(`campaigns.${name}`, props.campaign.id), {}, { preserveScroll: true });
};
const destroy = () => confirm('¿Borrar este borrador?') && router.delete(route('campaigns.destroy', props.campaign.id));

const tabs = [
    { value: null, label: 'Todos' },
    { value: 'leyeron', label: 'Leyeron' },
    { value: 'respondieron', label: 'Respondieron' },
    { value: 'compraron', label: 'Compraron' },
    { value: 'fallaron', label: 'No llegó' },
];
const setFilter = (v) => router.get(route('campaigns.show', props.campaign.id), v ? { filtro: v } : {}, { preserveScroll: true, preserveState: true, only: ['recipients', 'filter'] });

const messageStatus = {
    pending: ['En cola', 'neutral'],
    sent: ['Enviado', 'neutral'],
    delivered: ['Entregado', 'info'],
    read: ['Leído', 'success'],
    failed: ['Falló', 'danger'],
};

let timer = null;
onMounted(() => {
    if (['sending', 'scheduled'].includes(props.campaign.status)) {
        timer = setInterval(() => router.reload({ only: ['campaign', 'stats', 'recipients'], preserveScroll: true }), 10000);
    }
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <AuthenticatedLayout :title="campaign.name">
        <PageHeader :title="campaign.name" :back="route('campaigns.index')">
            <template #meta>
                <span class="mt-1 flex flex-wrap items-center gap-2 text-sm text-fg-subtle">
                    <UiBadge :tone="statusTone[campaign.status]" :dot="campaign.status === 'sending'">{{ statusLabel[campaign.status] }}</UiBadge>
                    <span v-if="campaign.status === 'scheduled'">para el {{ campaign.scheduled_at }}</span>
                    <span v-else-if="campaign.started_at">desde el {{ campaign.started_at }}<template v-if="campaign.finished_at"> hasta el {{ campaign.finished_at }}</template></span>
                </span>
            </template>
            <template v-if="campaign.editable">
                <UiButton v-if="campaign.status === 'draft'" variant="ghost" :icon="Trash2" @click="destroy">Borrar</UiButton>
                <UiButton :href="route('campaigns.edit', campaign.id)" :icon="Pencil">Editar</UiButton>
                <UiButton :icon="CalendarClock" :disabled="!!problem" @click="showSchedule = true">Programar</UiButton>
                <UiButton variant="primary" :icon="Send" :disabled="!!problem" :loading="launchForm.processing && launchForm.mode === 'now'" @click="sendNow">Enviar ahora</UiButton>
            </template>
            <UiButton v-if="campaign.status === 'sending'" :icon="Pause" @click="act('pause')">Pausar</UiButton>
            <UiButton v-if="campaign.status === 'paused'" variant="primary" :icon="Play" :disabled="!!problem" @click="act('resume')">Reanudar</UiButton>
            <UiButton v-if="['scheduled', 'sending', 'paused'].includes(campaign.status)" variant="danger-soft" :icon="XCircle" @click="act('cancel', 'Los clientes que faltan ya no la recibirán. ¿Cancelar la campaña?')">Cancelar</UiButton>
        </PageHeader>

        <div class="space-y-4">
            <UiAlert v-if="problem" tone="warning">{{ problem }}</UiAlert>
            <UiAlert v-if="launchForm.errors.template_name || launchForm.errors.scheduled_at" tone="danger">{{ launchForm.errors.template_name || launchForm.errors.scheduled_at }}</UiAlert>

            <div class="grid gap-4 lg:grid-cols-[1fr_340px]">
                <UiCard title="Resultados" :description="campaign.status === 'draft' ? 'Aparecen cuando la envíes.' : `Una compra cuenta si llega dentro de los 7 días siguientes al mensaje.`">
                    <div class="space-y-2.5">
                        <div v-for="(row, i) in funnel" :key="row.label" class="grid grid-cols-[110px_1fr_88px] items-center gap-3 text-sm">
                            <span class="text-fg-muted">{{ row.label }}</span>
                            <div class="h-5 overflow-hidden rounded bg-subtle">
                                <div class="h-full rounded bg-primary transition-[width] duration-500" :style="{ width: `${(row.value / max) * 100}%`, opacity: 1 - i * 0.1 }" />
                            </div>
                            <span class="text-right tabular-nums text-fg">{{ row.value }} <span class="text-xs text-fg-subtle">{{ i ? pct(row.value, stats.total) + '%' : '' }}</span></span>
                        </div>
                    </div>
                    <div class="mt-5 grid grid-cols-2 gap-3 border-t border-line pt-4 sm:grid-cols-4">
                        <div>
                            <p class="flex items-center gap-1.5 text-xs text-fg-subtle"><ShoppingBag class="h-3.5 w-3.5" /> Ventas</p>
                            <p class="text-lg font-semibold tabular-nums text-fg">{{ money(stats.revenue) }}</p>
                        </div>
                        <div>
                            <p class="flex items-center gap-1.5 text-xs text-fg-subtle"><UserX class="h-3.5 w-3.5" /> Pidieron la baja</p>
                            <p class="text-lg font-semibold tabular-nums text-fg">{{ stats.unsubscribed }}</p>
                        </div>
                        <div>
                            <p class="flex items-center gap-1.5 text-xs text-fg-subtle"><XCircle class="h-3.5 w-3.5" /> No llegó</p>
                            <p class="text-lg font-semibold tabular-nums text-fg">{{ stats.failed + stats.skipped }}</p>
                        </div>
                        <div>
                            <p class="flex items-center gap-1.5 text-xs text-fg-subtle"><CheckCheck class="h-3.5 w-3.5" /> Por enviar</p>
                            <p class="text-lg font-semibold tabular-nums text-fg">{{ stats.pending + stats.queued }}</p>
                        </div>
                    </div>
                </UiCard>

                <div class="space-y-4">
                    <UiCard title="Mensaje" :description="`${campaign.template_name} · ${campaign.template_language}`">
                        <WhatsAppPreview :body="preview" :header="null" :media="template?.header_format && ['IMAGE','VIDEO','DOCUMENT'].includes(template.header_format) ? 'Cabecera' : null" :buttons="(template?.buttons || []).map((b) => b.text)" label="Ejemplo para «Rosa»" />
                    </UiCard>
                    <UiCard title="Segmento">
                        <p class="text-sm text-fg">{{ segment }}</p>
                        <p class="mt-2 text-xs text-fg-subtle">{{ campaign.per_minute }} mensajes por minuto<template v-if="campaign.creator"> · creada por {{ campaign.creator }}</template></p>
                    </UiCard>
                </div>
            </div>

            <UiCard v-if="campaign.status !== 'draft' && campaign.status !== 'scheduled'" flush>
                <template #header>
                    <div class="flex w-full flex-wrap items-center justify-between gap-3">
                        <h3 class="font-semibold text-fg">Clientes</h3>
                        <UiTabs :model-value="filter || null" :options="tabs" size="sm" @update:model-value="setFilter" />
                    </div>
                </template>
                <UiEmpty v-if="!recipients.data.length" title="Nadie en esta lista" compact />
                <UiTable v-else min-width="640px">
                    <thead>
                        <tr><th>Cliente</th><th>Mensaje</th><th>Enviado</th><th>Resultado</th><th class="w-16"></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in recipients.data" :key="r.id">
                            <td class="font-medium text-fg">{{ r.name }}</td>
                            <td>
                                <UiBadge v-if="r.status === 'skipped'" size="xs" tone="neutral">Omitido</UiBadge>
                                <UiBadge v-else-if="r.status === 'pending'" size="xs">Por enviar</UiBadge>
                                <UiBadge v-else size="xs" :tone="messageStatus[r.message_status]?.[1]">{{ messageStatus[r.message_status]?.[0] || '—' }}</UiBadge>
                                <p v-if="r.skip_reason || r.error" class="mt-0.5 text-2xs text-fg-subtle">{{ r.skip_reason || r.error }}</p>
                            </td>
                            <td class="text-xs text-fg-subtle">{{ r.sent_at || '—' }}</td>
                            <td class="space-x-1">
                                <UiBadge v-if="r.order" size="xs" tone="success" :icon="ShoppingBag">#{{ r.order.id }} · {{ money(r.order.total) }}</UiBadge>
                                <UiBadge v-if="r.replied" size="xs" tone="info" :icon="MessageCircle">Respondió</UiBadge>
                                <UiBadge v-if="r.unsubscribed" size="xs" tone="danger" :icon="UserX">Baja</UiBadge>
                            </td>
                            <td class="text-right">
                                <Link v-if="r.conversation_id" :href="route('chat.show', r.conversation_id)" class="ui-link text-xs">Chat</Link>
                            </td>
                        </tr>
                    </tbody>
                </UiTable>
            </UiCard>
            <UiPagination v-if="recipients.links" :links="recipients.links" />
        </div>

        <UiModal :show="showSchedule" title="Programar envío" description="Hora de Lima. El segmento se calcula en ese momento." size="sm" @close="showSchedule = false">
            <UiField label="Fecha y hora" :error="launchForm.errors.scheduled_at">
                <UiInput v-model="launchForm.scheduled_at" type="datetime-local" />
            </UiField>
            <template #footer>
                <UiButton variant="ghost" @click="showSchedule = false">Volver</UiButton>
                <UiButton variant="primary" :icon="CalendarClock" :loading="launchForm.processing" :disabled="!launchForm.scheduled_at" @click="schedule">Programar</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
