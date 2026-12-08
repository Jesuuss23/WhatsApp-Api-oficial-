<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import axios from 'axios';
import {
    Calculator, CheckCircle2, CircleDot, Clock3, Headset, Pause, Play, Copy, ExternalLink, KeyRound, Loader2, Phone, PhoneCall, PhoneForwarded, PhoneIncoming,
    Plus, RefreshCw, ShieldCheck, Trash2, Voicemail,
} from 'lucide-vue-next';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiEmpty, UiField, UiInput, UiModal, UiSwitch, UiTabs, UiTextarea } from '@/Components/ui';

const props = defineProps({
    settings: Object,
    defaults: Object,
    numbers: Array,
    month: Object,
    webhookUrl: String,
    providers: Object,
});

const form = useForm({
    is_enabled: props.settings.is_enabled,
    provider: props.settings.provider || 'twilio',
    telnyx_api_key: '',
    telnyx_public_key: '',
    account_sid: props.settings.account_sid || '',
    auth_token: '',
    inbound_mode: props.settings.inbound_mode || 'forward',
    forward_to: props.settings.forward_to || '',
    ring_seconds: props.settings.ring_seconds || 25,
    greeting: props.settings.greeting || '',
    unavailable_message: props.settings.unavailable_message || '',
    rates: { ...props.settings.rates },
    business_hours_enabled: props.settings.business_hours_enabled,
    business_hours: JSON.parse(JSON.stringify(props.settings.business_hours || {})),
    after_hours_message: props.settings.after_hours_message || '',
    queue_enabled: props.settings.queue_enabled,
    queue_max_wait: props.settings.queue_max_wait || 120,
    hold_music_url: props.settings.hold_music_url || '',
    hold_message: props.settings.hold_message || '',
    voicemail_enabled: props.settings.voicemail_enabled,
    voicemail_message: props.settings.voicemail_message || '',
    record_calls: props.settings.record_calls,
    recording_notice: props.settings.recording_notice,
    recording_notice_text: props.settings.recording_notice_text || '',
    recording_delete_remote: props.settings.recording_delete_remote,
    recording_retention_days: props.settings.recording_retention_days || '',
    recording_transcribe: props.settings.recording_transcribe,
    recording_summarize: props.settings.recording_summarize,
});

// --- Horario ---------------------------------------------------------------------
const days = [
    ['1', 'Lunes'], ['2', 'Martes'], ['3', 'Miércoles'], ['4', 'Jueves'], ['5', 'Viernes'], ['6', 'Sábado'], ['7', 'Domingo'],
];
for (const [d] of days) {
    if (!Array.isArray(form.business_hours[d])) form.business_hours[d] = [];
}
function toggleDay(d, open) {
    form.business_hours[d] = open ? [{ open: '09:00', close: '18:00' }] : [];
}
function addRange(d) {
    const last = form.business_hours[d].at(-1);
    form.business_hours[d].push({ open: last?.close || '14:00', close: '18:00' });
}
function copyToWeekdays() {
    const base = JSON.parse(JSON.stringify(form.business_hours['1'] || []));
    ['2', '3', '4', '5'].forEach((d) => (form.business_hours[d] = JSON.parse(JSON.stringify(base))));
}

const holdAudio = ref(null);
const playingHold = ref(false);
function previewHold() {
    if (!holdAudio.value) return;
    if (playingHold.value) {
        holdAudio.value.pause();
        playingHold.value = false;
    } else {
        holdAudio.value.play().then(() => (playingHold.value = true)).catch(() => {});
    }
}

function save() {
    form.put(route('settings.telephony.update'), { preserveScroll: true, onSuccess: () => form.reset('auth_token', 'telnyx_api_key', 'telnyx_public_key') });
}

const testing = ref(false);
function test() {
    testing.value = true;
    router.post(route('settings.telephony.test'), {}, { preserveScroll: true, onFinish: () => (testing.value = false) });
}

// --- Números -----------------------------------------------------------------
const picker = reactive({ open: false, loading: false, error: null, numbers: [], connecting: null });

async function openPicker() {
    Object.assign(picker, { open: true, loading: true, error: null, numbers: [] });
    try {
        const { data } = await axios.get(route('settings.telephony.available'));
        picker.numbers = data.numbers;
    } catch (e) {
        picker.error = e.response?.data?.message || `No se pudo consultar ${providerName.value}.`;
    } finally {
        picker.loading = false;
    }
}

function connect(n) {
    if (n.in_use && !confirm(`${n.phone_number} ya tiene otro destino en ${providerName.value} (${n.voice_url}). Al conectarlo, sus llamadas entrarán al CRM. Si luego lo desconectas, vuelve a quedar como estaba. ¿Continuar?`)) {
        return;
    }
    picker.connecting = n.sid;
    router.post(route('settings.telephony.numbers.connect'), { sid: n.sid }, {
        preserveScroll: true,
        onSuccess: () => (picker.open = false),
        onFinish: () => (picker.connecting = null),
    });
}

function disconnect(n) {
    if (confirm(`¿Desconectar ${n.phone_number}? Sus llamadas dejarán de entrar al CRM y el número volverá a como estaba en ${providerName.value}.`)) {
        router.delete(route('settings.telephony.numbers.disconnect', n.id), { preserveScroll: true });
    }
}

function rotate() {
    if (confirm('Se generará una URL secreta nueva y se actualizará en tus números conectados. ¿Continuar?')) {
        router.post(route('settings.telephony.rotate-webhook'), {}, { preserveScroll: true });
    }
}

const copied = ref(false);
function copyWebhook() {
    navigator.clipboard?.writeText(props.webhookUrl);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
}

const modes = [
    { value: 'browser', label: 'Contestar en el navegador', icon: Headset },
    { value: 'forward', label: 'Desviar a un celular', icon: PhoneForwarded },
    { value: 'message', label: 'Solo mensaje', icon: Voicemail },
];

// --- Calculadora ---------------------------------------------------------------
const calc = reactive({
    numbers: Math.max(1, props.numbers.length),
    inbound: 300,
    outbound: 100,
    record: props.settings.record_calls,
});

const currency = computed(() => form.rates.currency || 'USD');
const r = (k) => Number(form.rates[k] || 0);

const estimate = computed(() => {
    const forwarding = form.inbound_mode === 'forward';
    const rows = [
        { label: `Alquiler de ${calc.numbers} número${calc.numbers === 1 ? '' : 's'}`, value: calc.numbers * r('number_monthly') },
        { label: `${calc.inbound} min de llamadas entrantes`, value: calc.inbound * r('inbound_per_min') },
    ];
    if (forwarding) {
        rows.push({ label: `Desvío al celular (${calc.inbound} min)`, value: calc.inbound * r('outbound_per_min') });
    }
    if (form.inbound_mode === 'browser') {
        rows.push({ label: `Navegador de los agentes (${calc.inbound + calc.outbound} min)`, value: (calc.inbound + calc.outbound) * r('browser_per_min') });
    }
    if (calc.outbound > 0) {
        rows.push({ label: `${calc.outbound} min de llamadas salientes`, value: calc.outbound * r('outbound_per_min') });
    }
    if (calc.record) {
        rows.push({ label: `Grabación (${calc.inbound + calc.outbound} min)`, value: (calc.inbound + calc.outbound) * r('recording_per_min') });
    }
    return { rows, total: rows.reduce((s, x) => s + x.value, 0) };
});

const fmt = (v, d = 2) => `${currency.value} ${Number(v || 0).toLocaleString('es-PE', { minimumFractionDigits: d, maximumFractionDigits: d })}`;

const rateFields = [
    { key: 'number_monthly', label: 'Número (al mes)' },
    { key: 'inbound_per_min', label: 'Entrante (por min)' },
    { key: 'outbound_per_min', label: 'Saliente (por min)' },
    { key: 'browser_per_min', label: 'Navegador (por min)' },
    { key: 'recording_per_min', label: 'Grabación (por min)' },
];

function resetRates() {
    form.rates = { ...props.defaults.rates };
}

// Proveedor guardado (el del formulario puede cambiar antes de guardar).
const providerName = computed(() => props.providers[props.settings.provider] || 'Twilio');
const formProviderName = computed(() => props.providers[form.provider] || 'Twilio');
const providerOptions = computed(() => Object.entries(props.providers).map(([value, label]) => ({ value, label })));
const switchingProvider = computed(() => form.provider !== props.settings.provider);
const consoles = { twilio: 'https://console.twilio.com/', telnyx: 'https://portal.telnyx.com/' };

const steps = computed(() => [
    { done: props.settings.has_credentials, title: 'Conecta tu cuenta', text: form.provider === 'telnyx'
        ? 'Pega la API Key y la Public Key de tu portal de Telnyx.'
        : 'Pega el Account SID y el Auth Token de tu consola de Twilio.' },
    { done: props.numbers.length > 0, title: 'Elige tu número', text: 'Lo configuramos solos para que sus llamadas entren aquí.' },
    { done: props.settings.ready, title: 'Activa y recibe', text: 'Cada llamada queda en el historial, ligada al cliente.' },
]);
</script>

<template>
    <AuthenticatedLayout title="Telefonía">
        <PageHeader title="Telefonía" description="Recibe las llamadas de tus clientes en el CRM con tu propia cuenta de Twilio o Telnyx.">
            <UiButton v-if="settings.ready" :icon="PhoneCall" :href="route('calls.index')">Ver llamadas</UiButton>
            <UiBadge :tone="settings.ready ? 'success' : 'neutral'" dot>{{ settings.ready ? `Activa · ${providerName}` : 'Inactiva' }}</UiBadge>
        </PageHeader>

        <div class="mx-auto max-w-5xl space-y-4">
            <!-- Pasos -->
            <div class="relative overflow-hidden rounded-2xl border border-line bg-gradient-to-br from-primary-soft/60 via-surface to-surface p-5 shadow-card">
                <div class="pointer-events-none absolute -right-10 -top-10 h-40 w-40 rounded-full bg-primary/10 blur-2xl" />
                <div class="relative flex flex-wrap items-start justify-between gap-4">
                    <div class="flex items-center gap-3">
                        <span class="inline-flex h-11 w-11 items-center justify-center rounded-xl bg-primary text-primary-fg shadow-sm"><Phone class="h-5 w-5" /></span>
                        <div>
                            <p class="font-semibold text-fg">{{ settings.account_name || `Tu cuenta de ${formProviderName}` }}</p>
                            <p class="text-sm text-fg-muted">Los minutos y los números se cobran en tu cuenta de {{ formProviderName }}, no en el CRM.</p>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <UiTabs v-model="form.provider" :options="providerOptions" />
                        <a :href="consoles[form.provider]" target="_blank" rel="noopener" class="ui-link inline-flex items-center gap-1 text-sm">Abrir {{ formProviderName }} <ExternalLink class="h-3.5 w-3.5" /></a>
                    </div>
                </div>
                <ol class="relative mt-5 grid gap-3 sm:grid-cols-3">
                    <li v-for="(s, i) in steps" :key="i" class="flex gap-3 rounded-xl border border-line/70 bg-surface/80 p-3">
                        <span :class="['inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold', s.done ? 'bg-success text-white' : 'bg-subtle text-fg-muted']">
                            <CheckCircle2 v-if="s.done" class="h-4 w-4" /><template v-else>{{ i + 1 }}</template>
                        </span>
                        <span class="min-w-0">
                            <span class="block text-sm font-medium text-fg">{{ s.title }}</span>
                            <span class="block text-xs text-fg-muted">{{ s.text }}</span>
                        </span>
                    </li>
                </ol>
            </div>

            <form id="telephony-form" class="space-y-4" @submit.prevent="save">
                <div class="grid gap-4 lg:grid-cols-5">
                    <!-- Cuenta -->
                    <UiCard :title="`Cuenta de ${formProviderName}`"
                        :description="form.provider === 'telnyx' ? 'En el portal de Telnyx: Account Settings → Keys & Credentials.' : 'En la consola de Twilio, en la portada (Account Info).'"
                        class="lg:col-span-3">
                        <div class="space-y-4">
                            <UiSwitch v-model="form.is_enabled" label="Activar telefonía" description="Muestra «Llamadas» en el menú y registra cada llamada." />
                            <UiAlert v-if="switchingProvider && numbers.length" tone="warning">Para cambiar a {{ formProviderName }} primero desconecta los números de {{ providerName }}.</UiAlert>
                            <div v-if="form.provider === 'telnyx'" class="grid gap-3 sm:grid-cols-2">
                                <UiField label="API Key" :error="form.errors.telnyx_api_key">
                                    <UiInput v-model="form.telnyx_api_key" type="password" class="font-mono" autocomplete="new-password"
                                        :placeholder="settings.telnyx_api_key_masked ? settings.telnyx_api_key_masked + ' (vacío = no cambiar)' : 'KEY...'" />
                                </UiField>
                                <UiField label="Public Key" hint="Sirve para comprobar que cada aviso viene de Telnyx." :error="form.errors.telnyx_public_key">
                                    <UiInput v-model="form.telnyx_public_key" class="font-mono" autocomplete="off"
                                        :placeholder="settings.has_telnyx_public_key ? 'guardada (vacío = no cambiar)' : 'Tu Public Key'" />
                                </UiField>
                            </div>
                            <div v-else class="grid gap-3 sm:grid-cols-2">
                                <UiField label="Account SID" :error="form.errors.account_sid">
                                    <UiInput v-model="form.account_sid" class="font-mono" placeholder="AC..." autocomplete="off" />
                                </UiField>
                                <UiField label="Auth Token" :error="form.errors.auth_token">
                                    <UiInput v-model="form.auth_token" type="password" class="font-mono" autocomplete="new-password"
                                        :placeholder="settings.auth_token_masked ? settings.auth_token_masked + ' (vacío = no cambiar)' : 'Tu Auth Token'" />
                                </UiField>
                            </div>
                            <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                                <div>
                                    <p v-if="settings.last_verified_at" class="flex items-center gap-1 text-fg-subtle"><ShieldCheck class="h-3.5 w-3.5 text-success" /> Verificada: {{ settings.last_verified_at }}</p>
                                    <p v-if="settings.last_error" class="text-danger">Último error: {{ settings.last_error }}</p>
                                    <p class="text-fg-subtle">Las llaves se guardan cifradas.</p>
                                </div>
                                <UiButton v-if="settings.has_credentials && !switchingProvider" size="sm" :icon="KeyRound" :loading="testing" @click="test">Probar conexión</UiButton>
                            </div>
                        </div>
                    </UiCard>

                    <!-- Números -->
                    <UiCard title="Números conectados" class="lg:col-span-2" flush>
                        <template #actions>
                            <UiButton size="xs" variant="soft" :icon="Plus" :disabled="!settings.has_credentials || switchingProvider" @click="openPicker">Agregar</UiButton>
                        </template>
                        <UiEmpty v-if="!numbers.length" compact :icon="Phone" title="Sin números todavía"
                            :description="settings.has_credentials ? 'Agrega uno de los números de tu cuenta.' : 'Primero guarda tus credenciales.'" />
                        <ul v-else class="divide-y divide-line">
                            <li v-for="n in numbers" :key="n.id" class="flex items-center gap-3 px-5 py-3">
                                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-success-soft text-success"><PhoneIncoming class="h-4 w-4" /></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block font-mono text-sm font-medium text-fg">{{ n.phone_number }}</span>
                                    <span class="block truncate text-xs text-fg-subtle">{{ n.friendly_name }} · {{ n.calls_month }} llamadas este mes</span>
                                    <span v-if="n.last_error" class="block text-xs text-danger">{{ n.last_error }}</span>
                                </span>
                                <UiButton size="xs" variant="danger-soft" :icon="Trash2" icon-only title="Desconectar" @click="disconnect(n)" />
                            </li>
                        </ul>
                    </UiCard>
                </div>

                <!-- Llamadas entrantes -->
                <UiCard title="Cuando entra una llamada" description="Elige quién contesta las llamadas de tus números.">
                    <div class="space-y-4">
                        <UiTabs v-model="form.inbound_mode" :options="modes" />
                        <UiAlert v-if="form.inbound_mode === 'browser'" tone="info">
                            Timbran a la vez todos los agentes que tengan el teléfono web en «Disponible» (abajo a la derecha del panel). Contesta el primero; los demás quedan libres para otras llamadas.
                            Necesitan permiso de «Llamadas», el panel abierto con https y aceptar el micrófono.
                        </UiAlert>
                        <div v-if="form.inbound_mode !== 'message'" class="grid gap-3 sm:grid-cols-3">
                            <UiField :label="form.inbound_mode === 'browser' ? 'Si nadie contesta, desviar a (opcional)' : 'Desviar al número'"
                                hint="Con código de país." :error="form.errors.forward_to" class="sm:col-span-2">
                                <UiInput v-model="form.forward_to" class="font-mono" placeholder="+51987654321" />
                            </UiField>
                            <UiField label="Timbrar (segundos)" :error="form.errors.ring_seconds">
                                <UiInput v-model.number="form.ring_seconds" type="number" min="5" max="60" />
                            </UiField>
                        </div>
                        <div class="grid gap-3 md:grid-cols-2">
                            <UiField label="Saludo al contestar (opcional)" hint="Se dice antes de pasar la llamada. Vacío = sin saludo." :error="form.errors.greeting">
                                <UiTextarea v-model="form.greeting" rows="2" :placeholder="defaults.greeting" />
                            </UiField>
                            <UiField label="Mensaje si nadie contesta" :error="form.errors.unavailable_message">
                                <UiTextarea v-model="form.unavailable_message" rows="2" :placeholder="defaults.unavailable_message" />
                            </UiField>
                        </div>
                    </div>
                </UiCard>

                <!-- Horario, cola y buzón -->
                <UiCard>
                    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-info-soft text-info"><Clock3 class="h-4 w-4" /></span>
                            <div>
                                <h3 class="font-semibold text-fg">Horario, espera y buzón de voz</h3>
                                <p class="text-sm text-fg-muted">Qué escucha el cliente fuera de horario, mientras espera y si nadie puede contestar.</p>
                            </div>
                        </div>
                        <UiBadge v-if="settings.business_hours_enabled" :tone="settings.is_open ? 'success' : 'neutral'" dot>{{ settings.is_open ? 'Abierto ahora' : 'Cerrado ahora' }}</UiBadge>
                    </div>

                    <div class="grid gap-6 lg:grid-cols-2">
                        <!-- Horario -->
                        <div class="space-y-3">
                            <UiSwitch v-model="form.business_hours_enabled" label="Horario de atención" description="Fuera de este horario no timbra a nadie (hora de Lima)." />
                            <div v-if="form.business_hours_enabled" class="space-y-1.5 rounded-xl border border-line p-3">
                                <div v-for="[d, label] in days" :key="d" class="flex flex-wrap items-center gap-2 py-1">
                                    <label class="flex w-28 items-center gap-2 text-sm text-fg">
                                        <input type="checkbox" class="rounded border-line text-primary focus:ring-primary" :checked="form.business_hours[d].length > 0" @change="toggleDay(d, $event.target.checked)" />
                                        {{ label }}
                                    </label>
                                    <template v-if="form.business_hours[d].length">
                                        <div v-for="(r, i) in form.business_hours[d]" :key="i" class="flex items-center gap-1">
                                            <input v-model="r.open" type="time" class="ui-input h-8 w-[6.5rem] px-2 text-sm" />
                                            <span class="text-fg-subtle">–</span>
                                            <input v-model="r.close" type="time" class="ui-input h-8 w-[6.5rem] px-2 text-sm" />
                                            <button v-if="form.business_hours[d].length > 1" type="button" class="px-1 text-fg-subtle hover:text-danger" aria-label="Quitar tramo" @click="form.business_hours[d].splice(i, 1)">×</button>
                                        </div>
                                        <button v-if="form.business_hours[d].length < 3" type="button" class="ui-link text-xs" @click="addRange(d)">+ tramo</button>
                                    </template>
                                    <span v-else class="text-sm text-fg-subtle">Cerrado</span>
                                </div>
                                <button type="button" class="ui-link text-xs" @click="copyToWeekdays">Copiar el lunes de martes a viernes</button>
                            </div>
                            <UiField v-if="form.business_hours_enabled" label="Mensaje fuera de horario" :error="form.errors.after_hours_message || form.errors.business_hours">
                                <UiTextarea v-model="form.after_hours_message" rows="2" :placeholder="defaults.after_hours_message" />
                            </UiField>
                        </div>

                        <div class="space-y-5">
                            <!-- Cola -->
                            <div class="space-y-3">
                                <UiSwitch v-model="form.queue_enabled" :disabled="form.inbound_mode !== 'browser'" label="Cola de espera con música"
                                    :description="form.inbound_mode === 'browser' ? 'Si los agentes están ocupados o no contestan, el cliente espera con música y se vuelve a intentar.' : 'Solo con «Contestar en el navegador».'" />
                                <div v-if="form.queue_enabled && form.inbound_mode === 'browser'" class="grid gap-3 sm:grid-cols-3">
                                    <UiField label="Espera máxima (seg)" :error="form.errors.queue_max_wait">
                                        <UiInput v-model.number="form.queue_max_wait" type="number" min="15" max="1800" />
                                    </UiField>
                                    <UiField label="Música de espera (URL mp3)" hint="Vacío = música clásica de Twilio." :error="form.errors.hold_music_url" class="sm:col-span-2">
                                        <div class="flex gap-2">
                                            <UiInput v-model="form.hold_music_url" class="flex-1 text-xs" :placeholder="defaults.hold_music_url" />
                                            <UiButton size="sm" :icon="playingHold ? Pause : Play" icon-only :title="playingHold ? 'Pausar' : 'Escuchar'" @click="previewHold" />
                                            <audio ref="holdAudio" :src="form.hold_music_url || defaults.hold_music_url" preload="none" @ended="playingHold = false" />
                                        </div>
                                    </UiField>
                                    <UiField label="Mensaje mientras espera" class="sm:col-span-3" :error="form.errors.hold_message">
                                        <UiTextarea v-model="form.hold_message" rows="2" :placeholder="defaults.hold_message" />
                                    </UiField>
                                </div>
                            </div>

                            <!-- Buzón -->
                            <div class="space-y-3">
                                <UiSwitch v-model="form.voicemail_enabled" label="Buzón de voz"
                                    description="Si nadie contesta (o fuera de horario), el cliente puede dejar un mensaje. Lo escuchas en «Llamadas»." />
                                <UiField v-if="form.voicemail_enabled" label="Mensaje antes del tono" :error="form.errors.voicemail_message">
                                    <UiTextarea v-model="form.voicemail_message" rows="2" :placeholder="defaults.voicemail_message" />
                                </UiField>
                            </div>
                        </div>
                    </div>
                </UiCard>

                <!-- Grabación -->
                <UiCard>
                    <div class="mb-4 flex items-center gap-3">
                        <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-danger-soft text-danger"><CircleDot class="h-4 w-4" /></span>
                        <div>
                            <h3 class="font-semibold text-fg">Grabación de llamadas</h3>
                            <p class="text-sm text-fg-muted">Se graba desde que contestan, en dos canales, y el audio se guarda en tu almacenamiento.</p>
                        </div>
                    </div>
                    <div class="grid gap-5 lg:grid-cols-2">
                        <div class="space-y-4">
                            <UiSwitch v-model="form.record_calls" label="Grabar llamadas" description="Entrantes y salientes. Escuchan las grabaciones los administradores y supervisores, y cada agente las suyas." @update:model-value="(v) => (calc.record = v)" />
                            <template v-if="form.record_calls">
                                <UiSwitch v-model="form.recording_notice" label="Avisar al cliente que se graba" description="Se dice al entrar la llamada, antes de pasarla. Recomendado." />
                                <UiField v-if="form.recording_notice" label="Aviso" :error="form.errors.recording_notice_text">
                                    <UiInput v-model="form.recording_notice_text" :placeholder="defaults.recording_notice_text" />
                                </UiField>
                                <p class="text-xs text-fg-subtle">En las llamadas salientes el aviso no suena: menciónalo al saludar.</p>
                            </template>
                        </div>
                        <div v-if="form.record_calls" class="space-y-4">
                            <UiSwitch v-model="form.recording_delete_remote" :label="`Borrar de ${formProviderName} al descargarla`" description="Queda solo en tu almacenamiento y no pagas por guardarla allá." />
                            <UiField label="Conservar grabaciones (días)" hint="Vacío = para siempre. Al vencer se borra el audio; la transcripción se queda." :error="form.errors.recording_retention_days">
                                <UiInput v-model.number="form.recording_retention_days" type="number" min="1" max="3650" placeholder="Para siempre" class="w-40" />
                            </UiField>
                            <UiSwitch v-model="form.recording_transcribe" label="Transcribir (también los mensajes de voz)"
                                :description="settings.has_transcription_key ? 'Con la llave de audios de la IA (Whisper).' : 'Primero pon la «Llave OpenAI para audios» en Motor de IA.'"
                                :disabled="!settings.has_transcription_key" />
                            <UiSwitch v-if="form.recording_transcribe" v-model="form.recording_summarize" label="Resumen con IA"
                                :description="settings.has_ai ? 'Motivo, acuerdos y siguiente paso, con el motor de IA (cuenta en su gasto).' : 'Configura el Motor de IA para usarlo.'"
                                :disabled="!settings.has_ai" />
                        </div>
                    </div>
                </UiCard>

                <!-- Calculadora -->
                <UiCard>
                    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-accent-soft text-accent"><Calculator class="h-4 w-4" /></span>
                            <div>
                                <h3 class="font-semibold text-fg">Calculadora de costos</h3>
                                <p class="text-sm text-fg-muted">Estimado mensual en tu cuenta de {{ formProviderName }}. Ajusta las tarifas a las de tu país y proveedor.</p>
                            </div>
                        </div>
                        <div class="text-right text-xs text-fg-subtle">
                            <p>Este mes, real</p>
                            <p class="text-base font-semibold text-fg tabular-nums">{{ month.currency }} {{ Number(month.cost).toFixed(2) }}</p>
                            <p>{{ month.calls }} llamadas · {{ month.minutes }} min</p>
                        </div>
                    </div>

                    <div class="grid gap-5 lg:grid-cols-2">
                        <div class="space-y-4">
                            <div class="grid grid-cols-3 gap-3">
                                <UiField label="Números"><UiInput v-model.number="calc.numbers" type="number" min="1" /></UiField>
                                <UiField label="Min entrantes"><UiInput v-model.number="calc.inbound" type="number" min="0" /></UiField>
                                <UiField label="Min salientes"><UiInput v-model.number="calc.outbound" type="number" min="0" /></UiField>
                            </div>
                            <UiCheckbox v-model="calc.record" label="Incluir grabación de llamadas" />
                            <details class="rounded-lg border border-line px-3 py-2 text-sm">
                                <summary class="cursor-pointer font-medium text-fg">Tarifas ({{ currency }})</summary>
                                <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3">
                                    <UiField label="Moneda"><UiInput v-model="form.rates.currency" maxlength="8" /></UiField>
                                    <UiField v-for="f in rateFields" :key="f.key" :label="f.label">
                                        <UiInput v-model="form.rates[f.key]" type="number" step="0.0001" min="0" />
                                    </UiField>
                                </div>
                                <div class="mt-2 flex justify-between text-xs text-fg-subtle">
                                    <span>Se guardan con el botón Guardar.</span>
                                    <button type="button" class="ui-link" @click="resetRates">Usar tarifas de referencia</button>
                                </div>
                            </details>
                        </div>

                        <div class="rounded-xl bg-subtle/60 p-4">
                            <ul class="space-y-2 text-sm">
                                <li v-for="row in estimate.rows" :key="row.label" class="flex justify-between gap-3">
                                    <span class="text-fg-muted">{{ row.label }}</span>
                                    <span class="tabular-nums text-fg">{{ fmt(row.value) }}</span>
                                </li>
                            </ul>
                            <div class="mt-3 flex items-end justify-between border-t border-line pt-3">
                                <span class="text-sm font-medium text-fg">Total estimado al mes</span>
                                <span class="text-2xl font-semibold tracking-tight text-fg tabular-nums">{{ fmt(estimate.total) }}</span>
                            </div>
                            <p class="mt-2 text-xs text-fg-subtle">Las tarifas de referencia son las públicas de Twilio para números locales; si usas Telnyx, pon las de tu plan. El precio real de cada llamada aparece en el historial.</p>
                        </div>
                    </div>
                </UiCard>

                <UiAlert v-if="Object.keys(form.errors).length" tone="danger">
                    <p v-for="(e, f) in form.errors" :key="f">{{ e }}</p>
                </UiAlert>

                <div class="sticky bottom-3 z-10 flex justify-end">
                    <UiButton type="submit" variant="primary" :loading="form.processing" class="shadow-lg">Guardar cambios</UiButton>
                </div>
            </form>

            <UiCard title="Webhook" :description="settings.provider === 'telnyx' ? 'Se configura sola en la aplicación TeXML que creamos en tu cuenta de Telnyx.' : 'Se configura sola en cada número que conectas. No tienes que pegarla en Twilio.'">
                <div class="flex gap-2">
                    <UiInput :model-value="webhookUrl" readonly class="flex-1 font-mono text-xs" />
                    <UiButton :icon="Copy" @click="copyWebhook">{{ copied ? 'Copiado' : 'Copiar' }}</UiButton>
                </div>
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs text-fg-subtle">
                    <span>Último aviso de {{ providerName }}: {{ settings.last_webhook_at || 'ninguno todavía' }}</span>
                    <UiButton size="xs" variant="danger-soft" :icon="RefreshCw" @click="rotate">Generar URL nueva</UiButton>
                </div>
            </UiCard>
        </div>

        <UiModal :show="picker.open" title="Agregar número" :description="`Números activos de tu cuenta de ${providerName}. Para comprar uno nuevo, hazlo en ${providerName}.`" @close="picker.open = false">
            <div v-if="picker.loading" class="flex items-center justify-center gap-2 py-10 text-sm text-fg-muted"><Loader2 class="h-4 w-4 animate-spin" /> Consultando {{ providerName }}…</div>
            <UiAlert v-else-if="picker.error" tone="danger">{{ picker.error }}</UiAlert>
            <UiEmpty v-else-if="!picker.numbers.length" compact :icon="Phone" title="Tu cuenta no tiene números" :description="`Compra uno en ${providerName} y vuelve aquí.`" />
            <ul v-else class="divide-y divide-line rounded-lg border border-line">
                <li v-for="n in picker.numbers" :key="n.sid" class="flex items-center gap-3 px-4 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block font-mono text-sm font-medium text-fg">{{ n.phone_number }}</span>
                        <span class="block truncate text-xs text-fg-subtle">{{ n.friendly_name }}</span>
                        <span v-if="n.in_use && !n.connected" class="block truncate text-xs text-warning">Ahora va a: {{ n.voice_url }}</span>
                        <span v-if="!n.voice" class="block text-xs text-danger">Este número no admite llamadas</span>
                    </span>
                    <UiBadge v-if="n.connected" tone="success" dot>Conectado</UiBadge>
                    <UiButton v-else size="sm" variant="primary" :disabled="!n.voice" :loading="picker.connecting === n.sid" @click="connect(n)">Conectar</UiButton>
                </li>
            </ul>
        </UiModal>
    </AuthenticatedLayout>
</template>
