<script setup>
import { reactive, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import {
    AlertTriangle, ArrowDownLeft, ArrowUpRight, CheckCircle2, Clock, Copy, Eye, KeyRound, PackageCheck, PackageX, RotateCw, Send, Timer,
    FileJson,
} from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import {
    PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiEmpty, UiField, UiInput, UiPagination, UiSelect, UiStat, UiSwitch, UiTable, UiTabs,
} from '@/Components/ui';

const props = defineProps({
    settings: Object,
    eventOptions: Array,
    fulfillmentStatuses: Object,
    inboundUrl: String,
    stats: Object,
    deliveries: Object,
    filter: String,
    maxAttempts: Number,
});

const form = useForm({
    is_active: props.settings.is_active,
    url: props.settings.url || '',
    auth_type: props.settings.auth_type,
    auth_header: props.settings.auth_header || '',
    auth_secret: '',
    events: [...props.settings.events],
    reserve_minutes: props.settings.reserve_minutes,
});

const authOptions = [
    { value: 'none', label: 'Solo la firma' },
    { value: 'bearer', label: 'Token (Bearer)' },
    { value: 'header', label: 'Cabecera propia' },
];
const reserveOptions = [
    { value: 0, label: 'No reservar' },
    { value: 30, label: '30 minutos' },
    { value: 60, label: '1 hora' },
    { value: 120, label: '2 horas' },
    { value: 360, label: '6 horas' },
    { value: 1440, label: '24 horas' },
];

function save() {
    form.put(route('order-sync.update'), { preserveScroll: true, onSuccess: () => form.reset('auth_secret') });
}

// --- Prueba ---------------------------------------------------------------
const testing = ref(false);
const testResult = ref(null);
async function test() {
    testing.value = true;
    testResult.value = null;
    try {
        const { data } = await axios.post(route('order-sync.test'));
        testResult.value = data;
    } catch (e) {
        testResult.value = e.response?.data || { ok: false, message: 'No se pudo probar.' };
    } finally {
        testing.value = false;
    }
}

// --- Secreto y URL de vuelta -----------------------------------------------
const copied = ref(null);
const secret = ref(null);
function copy(text, key) {
    navigator.clipboard?.writeText(text);
    copied.value = key;
    setTimeout(() => (copied.value = null), 2000);
}
async function reveal() {
    const { data } = await axios.post(route('order-sync.reveal-secret'));
    secret.value = data.secret;
}
function rotate() {
    if (confirm('El secreto actual dejará de funcionar en los dos sentidos y tendrás que actualizarlo en tu otro sistema. ¿Continuar?')) {
        secret.value = null;
        router.post(route('order-sync.rotate-secret'), {}, { preserveScroll: true });
    }
}

// --- Registro ---------------------------------------------------------------
const tabs = [
    { value: null, label: 'Todos' },
    { value: 'pending', label: 'Reintentando' },
    { value: 'failed', label: 'Fallaron' },
    { value: 'sent', label: 'Enviados' },
];
const setFilter = (v) => router.get(route('order-sync.edit'), v ? { status: v } : {}, { preserveScroll: true, preserveState: true, only: ['deliveries', 'filter'] });
const eventLabels = { 'order.created': 'Registrado', 'order.confirmed': 'Confirmado', 'order.status_changed': 'Cambio de estado', 'order.cancelled': 'Cancelado' };
const open = reactive({});
const retry = (d) => router.post(route('order-sync.retry', d.id), {}, { preserveScroll: true });
const retryFailed = () => router.post(route('order-sync.retry-failed'), {}, { preserveScroll: true });
</script>

<template>
    <AuthenticatedLayout title="Sistema de pedidos">
        <PageHeader title="Sistema de pedidos" description="Envía cada pedido a tu otro sistema (inventario, ERP) y recibe de vuelta cómo va.">
            <UiBadge :tone="settings.is_active ? (settings.consecutive_failures ? 'danger' : 'success') : 'neutral'" dot>
                {{ settings.is_active ? (settings.consecutive_failures ? 'Con errores' : 'Conectado') : 'Apagado' }}
            </UiBadge>
            <UiButton :href="route('integrations.docs', 'pedidos')" :icon="FileJson" size="sm">Formato de datos (JSON)</UiButton>
        </PageHeader>

        <div class="mx-auto max-w-5xl space-y-4">
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <UiStat label="Pedidos enviados" :value="stats.sent" hint="Últimas 24 h" :icon="PackageCheck" tone="success" />
                <UiStat label="Reintentando" :value="stats.pending" hint="Se reenvían solos" :icon="RotateCw" tone="warning" />
                <UiStat label="No llegaron" :value="stats.failed" hint="Últimos 7 días" :icon="PackageX" tone="danger" />
                <UiStat label="Pedidos con stock apartado" :value="stats.reserved" :hint="stats.avg_ms ? `Respuesta media ${stats.avg_ms} ms` : 'Esperando pago o validación'" :icon="Timer" />
            </div>

            <UiAlert v-if="settings.is_active && settings.consecutive_failures" tone="danger">
                Los últimos {{ settings.consecutive_failures }} intentos fallaron: {{ settings.last_error }}
                <span class="block text-xs opacity-80">Se reintenta solo hasta {{ maxAttempts }} veces por pedido (unas 5 horas). Último envío correcto: {{ settings.last_success_at || 'ninguno' }}.</span>
            </UiAlert>

            <UiCard>
                <template #header>
                    <div class="flex items-center gap-2"><ArrowUpRight class="h-4 w-4 text-primary" /><h2 class="text-sm font-semibold text-fg">Pedidos hacia tu sistema</h2></div>
                </template>
                <form id="sync-form" class="space-y-5" @submit.prevent="save">
                    <UiSwitch v-model="form.is_active" label="Enviar pedidos a mi otro sistema" description="Cada evento sale firmado y, si tu sistema no responde, se reintenta con espera creciente." />

                    <div class="grid gap-4 md:grid-cols-[1fr_200px]">
                        <UiField label="URL que recibe los pedidos (POST)" :error="form.errors.url" required>
                            <UiInput v-model="form.url" type="url" class="font-mono" placeholder="https://tu-sistema.pe/api/pedidos" />
                        </UiField>
                        <UiField label="Autenticación extra">
                            <UiSelect v-model="form.auth_type" :options="authOptions" />
                        </UiField>
                    </div>
                    <div v-if="form.auth_type !== 'none'" class="grid gap-4 md:grid-cols-2">
                        <UiField v-if="form.auth_type === 'header'" label="Nombre de la cabecera" :error="form.errors.auth_header">
                            <UiInput v-model="form.auth_header" class="font-mono" placeholder="X-Api-Key" />
                        </UiField>
                        <UiField :label="form.auth_type === 'bearer' ? 'Token' : 'Valor'" :error="form.errors.auth_secret">
                            <UiInput v-model="form.auth_secret" type="password" autocomplete="new-password" class="font-mono" :placeholder="settings.has_auth_secret ? 'guardado (vacío = no cambiar)' : ''" />
                        </UiField>
                    </div>

                    <UiField label="Qué se envía" :error="form.errors.events">
                        <div class="grid gap-2 sm:grid-cols-2">
                            <div v-for="o in eventOptions" :key="o.value" class="rounded-lg border border-line px-3 py-2.5">
                                <UiCheckbox v-model="form.events" :value="o.value" :label="o.label" />
                            </div>
                        </div>
                    </UiField>

                    <UiField label="Apartar stock mientras el cliente paga" hint="Las unidades de un pedido pendiente de pago no se ofrecen a otros clientes durante este tiempo. Con «Pago por validar» quedan apartadas hasta que el asesor decide." :error="form.errors.reserve_minutes">
                        <UiSelect v-model.number="form.reserve_minutes" :options="reserveOptions" class="sm:w-56" />
                    </UiField>

                    <UiAlert v-if="testResult" :tone="testResult.ok ? 'success' : 'danger'">
                        {{ testResult.ok ? 'Tu sistema recibió el pedido de prueba.' : 'La prueba falló.' }} {{ testResult.message }}
                        <pre v-if="testResult.response" class="mt-2 max-h-32 overflow-auto whitespace-pre-wrap rounded bg-canvas/60 p-2 text-2xs">{{ testResult.response }}</pre>
                    </UiAlert>
                </form>
                <template #footer>
                    <div class="flex w-full flex-wrap items-center justify-between gap-3">
                        <p class="text-xs text-fg-subtle">Qué enviamos y qué aceptamos: <Link :href="route('integrations.docs', 'pedidos')" class="ui-link">formato de datos</Link>.</p>
                        <div class="flex gap-2">
                            <UiButton :icon="Send" :loading="testing" :disabled="!settings.url" @click="test">Enviar prueba</UiButton>
                            <UiButton type="submit" form="sync-form" variant="primary" :loading="form.processing">Guardar</UiButton>
                        </div>
                    </div>
                </template>
            </UiCard>

            <UiCard>
                <template #header>
                    <div class="flex items-center gap-2"><ArrowDownLeft class="h-4 w-4 text-accent" /><h2 class="text-sm font-semibold text-fg">Estado de vuelta desde tu sistema</h2></div>
                </template>
                <div class="space-y-3 text-sm">
                    <p class="text-fg-muted">
                        Tu sistema avisa aquí cómo va cada pedido:
                        <span v-for="(label, key) in fulfillmentStatuses" :key="key" class="mx-0.5 inline-block rounded bg-subtle px-1.5 py-0.5 font-mono text-2xs text-fg">{{ key }}</span>.
                        Se ve en la ficha del cliente en el chat, y «preparando» y «despachado» pueden avisar al cliente desde Avisos automáticos.
                    </p>
                    <UiField label="URL de vuelta">
                        <div class="flex gap-2">
                            <UiInput :model-value="inboundUrl" readonly class="flex-1 font-mono" />
                            <UiButton :icon="Copy" @click="copy(inboundUrl, 'url')">{{ copied === 'url' ? 'Copiado' : 'Copiar' }}</UiButton>
                        </div>
                    </UiField>
                    <UiField label="Secreto para firmar (el mismo en los dos sentidos)">
                        <div class="flex gap-2">
                            <UiInput :model-value="secret || '••••••••••••••••••••••••'" readonly class="flex-1 font-mono" />
                            <UiButton v-if="!secret" :icon="Eye" @click="reveal">Mostrar</UiButton>
                            <UiButton v-else :icon="Copy" @click="copy(secret, 'secret')">{{ copied === 'secret' ? 'Copiado' : 'Copiar' }}</UiButton>
                        </div>
                    </UiField>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p v-if="!settings.is_active" class="text-xs text-warning">La URL de vuelta responde solo con la conexión activada.</p>
                        <UiButton size="xs" variant="danger-soft" class="ml-auto" :icon="KeyRound" @click="rotate">Generar secreto nuevo</UiButton>
                    </div>
                </div>
            </UiCard>

            <UiCard title="Registro de envíos" flush>
                <template #actions>
                    <UiButton v-if="stats.failed" size="xs" :icon="RotateCw" @click="retryFailed">Reenviar los que fallaron</UiButton>
                </template>
                <div class="border-b border-line px-4 py-2.5">
                    <UiTabs :model-value="filter || null" :options="tabs" size="sm" @update:model-value="setFilter" />
                </div>
                <UiEmpty v-if="!deliveries.data.length" title="Sin envíos todavía" description="Aquí aparecerá cada pedido enviado a tu sistema, con su respuesta." />
                <UiTable v-else min-width="720px">
                    <thead>
                        <tr><th>Fecha</th><th>Pedido</th><th>Evento</th><th>Resultado</th><th class="text-right">Intentos</th><th></th></tr>
                    </thead>
                    <tbody>
                        <template v-for="d in deliveries.data" :key="d.id">
                            <tr class="cursor-pointer" @click="open[d.id] = !open[d.id]">
                                <td class="whitespace-nowrap text-fg-subtle">{{ d.created_at }}</td>
                                <td class="text-fg">
                                    <span v-if="d.order_id">#{{ d.order_id }}</span>
                                    <span v-if="d.client" class="text-fg-muted"> · {{ d.client }}</span>
                                    <span v-if="d.external_ref" class="ml-1 whitespace-nowrap rounded bg-subtle px-1 font-mono text-2xs text-fg-muted">{{ d.external_ref }}</span>
                                </td>
                                <td>{{ eventLabels[d.event] || d.event }}</td>
                                <td>
                                    <UiBadge v-if="d.status === 'sent'" tone="success" size="xs" :icon="CheckCircle2">Llegó · {{ d.last_status }}</UiBadge>
                                    <span v-else-if="d.status === 'pending'" class="flex items-start gap-1.5 text-xs text-warning">
                                        <Clock class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                        {{ d.attempts ? `${d.last_error} Próximo intento ${d.next_attempt_at || 'en curso'}.` : 'Enviando…' }}
                                    </span>
                                    <span v-else class="flex items-start gap-1.5 text-xs text-danger"><AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ d.last_error }}</span>
                                </td>
                                <td class="text-right tabular-nums">{{ d.attempts }}/{{ maxAttempts }}</td>
                                <td class="text-right" @click.stop>
                                    <UiButton v-if="d.status !== 'sent'" size="xs" variant="ghost" :icon="RotateCw" @click="retry(d)">Reenviar</UiButton>
                                </td>
                            </tr>
                            <tr v-if="open[d.id]">
                                <td colspan="6" class="bg-subtle/50 text-xs">
                                    <p class="text-fg-muted">
                                        <span v-if="d.sent_at">Entregado {{ d.sent_at }}</span>
                                        <span v-if="d.duration_ms"> · {{ d.duration_ms }} ms</span>
                                        <span v-if="d.last_status"> · HTTP {{ d.last_status }}</span>
                                    </p>
                                    <pre v-if="d.response" class="mt-1 max-h-40 overflow-auto whitespace-pre-wrap font-mono text-2xs text-fg">{{ d.response }}</pre>
                                    <p v-else class="mt-1 text-fg-subtle">Sin respuesta guardada.</p>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </UiTable>
                <UiPagination v-if="deliveries.links" :links="deliveries.links" class="px-4" />
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
