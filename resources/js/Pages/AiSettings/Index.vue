<script setup>
import { computed, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { Brain, CreditCard, DollarSign, Pencil, PlugZap, Plus, ScrollText, Sparkles, Trash2, Truck, UserRound, X, Zap } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiSelect, UiSwitch, UiTable, UiTabs, UiTextarea } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    settings: Object,
    providers: Object,
    modelOptions: Object,
    modelPrices: Object,
    efforts: Object,
    budgetActions: Object,
    spend: Object,
    defaultSystemMessages: Object,
    defaultKeywords: Array,
    stats: Object,
    paymentMethods: Array,
    deliveryZones: Array,
});

const tabs = [
    { value: 'engine', label: 'Motor de IA', icon: Zap },
    { value: 'personality', label: 'Identidad y derivación', icon: UserRound },
    { value: 'payments', label: 'Métodos de pago', icon: CreditCard },
    { value: 'delivery', label: 'Zonas de delivery', icon: Truck },
];
const activeTab = ref('engine');

// ---------------------------------------------------------------------
// Motor
// ---------------------------------------------------------------------
const systemMessageLabels = {
    handoff: 'Al derivar a un asesor',
    fallback: 'Si la IA falla',
    payment_received: 'Pago confirmado ({monto}, {pedido})',
    payment_link: 'Envío del link de pago ({monto}, {horas}, {link})',
};
const providerOptions = [
    { value: 'anthropic', label: 'Anthropic (Claude)' },
    { value: 'openai', label: 'OpenAI' },
    { value: 'gemini', label: 'Google (Gemini)' },
];

const engineForm = useForm({
    provider: props.settings?.provider || 'anthropic',
    model: props.settings?.model || '',
    ai_effort: props.settings?.ai_effort || 'low',
    price_cache_read_per_million: props.settings?.price_cache_read_per_million ?? null,
    price_cache_write_per_million: props.settings?.price_cache_write_per_million ?? null,
    monthly_budget: props.settings?.monthly_budget ?? null,
    budget_alert_percent: props.settings?.budget_alert_percent ?? 80,
    budget_action: props.settings?.budget_action || 'alert',
    api_key: '',
    transcription_api_key: '',
    temperature: props.settings?.temperature ?? 0.4,
    max_output_tokens: props.settings?.max_output_tokens ?? 800,
    history_messages: props.settings?.history_messages ?? 20,
    debounce_seconds: props.settings?.debounce_seconds ?? 8,
    max_ai_replies: props.settings?.max_ai_replies ?? 15,
    price_input_per_million: props.settings?.price_input_per_million ?? 0,
    price_output_per_million: props.settings?.price_output_per_million ?? 0,
    system_messages: { ...(props.settings?.system_messages || {}) },
});

const CUSTOM = '__custom';
const knownModels = computed(() => (props.modelOptions?.[engineForm.provider] || []).map((o) => o.value));
const modelChoice = ref(!engineForm.model || knownModels.value.includes(engineForm.model) ? engineForm.model : CUSTOM);
const modelSelectOptions = computed(() => [
    { value: '', label: `Recomendado (${props.providers[engineForm.provider]})` },
    ...(props.modelOptions?.[engineForm.provider] || []),
    { value: CUSTOM, label: 'Otro modelo…' },
]);
function pickModel(value) {
    modelChoice.value = value;
    if (value !== CUSTOM) engineForm.model = value;
}
function pickProvider(value) {
    engineForm.provider = value;
    engineForm.model = '';
    modelChoice.value = '';
}
const isClaude5 = computed(() => engineForm.provider === 'anthropic' && /^claude-(opus|sonnet|haiku|fable|mythos)-[5-9]/.test(engineForm.model || props.providers.anthropic));
// Gemini 3 en adelante ignora la temperatura (Google recomienda no tocarla).
const isModernGemini = computed(() => engineForm.provider === 'gemini' && !/^gemini-[12][.-]/.test(engineForm.model || props.providers.gemini));
const providerChanged = computed(() => engineForm.provider !== (props.settings?.provider || 'anthropic'));
const listPrice = computed(() => props.modelPrices?.[engineForm.model || props.providers[engineForm.provider]] || null);
const effortOptions = computed(() => Object.entries(props.efforts || {}).map(([value, label]) => ({ value, label })));
const budgetActionOptions = computed(() => Object.entries(props.budgetActions || {}).map(([value, label]) => ({ value, label })));
const usd = (n, d = 2) => 'US$ ' + Number(n || 0).toFixed(d);

function saveEngine() {
    engineForm.put(route('ai-settings.engine.update'), {
        preserveScroll: true,
        onSuccess: () => engineForm.reset('api_key', 'transcription_api_key'),
    });
}

const testing = ref(false);
function testEngine() {
    testing.value = true;
    router.post(route('ai-settings.engine.test'), {}, { preserveScroll: true, onFinish: () => (testing.value = false) });
}

// ---------------------------------------------------------------------
// Identidad y derivación
// ---------------------------------------------------------------------
const toneOptions = [
    { value: 'amigable', label: 'Amigable y cercano' },
    { value: 'formal', label: 'Profesional y formal' },
    { value: 'vendedor', label: 'Persuasivo, enfocado al cierre' },
];

const settingsForm = useForm({
    business_name: props.settings?.business_name || '',
    bot_name: props.settings?.bot_name || 'Asistente',
    bot_role: props.settings?.bot_role || 'Asesor de Ventas',
    tone: props.settings?.tone || 'amigable',
    is_global_active: props.settings?.is_global_active ?? true,
    read_audio_enabled: props.settings?.read_audio_enabled ?? true,
    read_images_enabled: props.settings?.read_images_enabled ?? true,
    handoff_keywords_raw: (props.settings?.handoff_keywords || props.defaultKeywords || []).join(', '),
});

function saveSettings() {
    settingsForm
        .transform(({ handoff_keywords_raw, ...data }) => ({
            ...data,
            handoff_keywords: handoff_keywords_raw.split(',').map((k) => k.trim()).filter(Boolean),
        }))
        .post(route('ai-settings.update'), { preserveScroll: true });
}

function toggleGlobal(value) {
    settingsForm.is_global_active = value;
    saveSettings();
}

// ---------------------------------------------------------------------
// Métodos de pago
// ---------------------------------------------------------------------
const paymentTypes = [
    { value: 'yape', label: 'Yape' },
    { value: 'plin', label: 'Plin' },
    { value: 'bcp', label: 'BCP' },
    { value: 'bbva', label: 'BBVA' },
    { value: 'interbank', label: 'Interbank' },
    { value: 'transferencia', label: 'Otra transferencia' },
    { value: 'efectivo', label: 'Efectivo / contra entrega' },
    { value: 'culqi', label: 'Pago en línea (link Culqi)' },
];
const typeLabel = (t) => paymentTypes.find((p) => p.value === t)?.label ?? t;

const editingPaymentId = ref(null);
const paymentForm = useForm({
    type: 'yape',
    title: '',
    account_number: '',
    account_holder: '',
    instructions: '',
    qr_image: null,
});
const qrInput = ref(null);

function openEditPayment(method) {
    editingPaymentId.value = method.id;
    paymentForm.clearErrors();
    paymentForm.type = method.type;
    paymentForm.title = method.title;
    paymentForm.account_number = method.account_number;
    paymentForm.account_holder = method.account_holder;
    paymentForm.instructions = method.instructions || '';
    paymentForm.qr_image = null;
    if (qrInput.value) qrInput.value.value = '';
}

function cancelEditPayment() {
    editingPaymentId.value = null;
    paymentForm.reset();
    paymentForm.clearErrors();
    if (qrInput.value) qrInput.value.value = '';
}

function submitPayment() {
    const done = { preserveScroll: true, onSuccess: cancelEditPayment };
    if (editingPaymentId.value) {
        // PUT con archivo: se envía como POST multipart con _method=put.
        paymentForm
            .transform((data) => ({ ...data, _method: 'put' }))
            .post(route('ai-settings.payment-methods.update', editingPaymentId.value), { ...done, forceFormData: true });
    } else {
        paymentForm.transform((data) => data).post(route('ai-settings.payment-methods.store'), done);
    }
}

function togglePaymentActive(method) {
    router.put(route('ai-settings.payment-methods.update', method.id), { is_active: !method.is_active }, { preserveScroll: true });
}

function deletePaymentMethod(method) {
    if (confirm(`¿Eliminar “${method.title}”? La IA dejará de ofrecerlo.`)) {
        router.delete(route('ai-settings.payment-methods.destroy', method.id), { preserveScroll: true });
    }
}

// ---------------------------------------------------------------------
// Zonas de delivery
// ---------------------------------------------------------------------
const editingZoneId = ref(null);
const zoneForm = useForm({
    zone_name: '',
    districts_raw: '',
    cost: 0,
    free_shipping_min_amount: null,
    estimated_time: '24 a 48 horas',
});

function editZone(zone) {
    editingZoneId.value = zone.id;
    zoneForm.clearErrors();
    zoneForm.zone_name = zone.zone_name;
    zoneForm.districts_raw = (zone.districts || []).join(', ');
    zoneForm.cost = zone.cost;
    zoneForm.free_shipping_min_amount = zone.free_shipping_min_amount;
    zoneForm.estimated_time = zone.estimated_time || '24 a 48 horas';
}

function cancelZone() {
    editingZoneId.value = null;
    zoneForm.reset();
    zoneForm.clearErrors();
}

function submitZone() {
    const t = zoneForm.transform(({ districts_raw, ...data }) => ({
        ...data,
        districts: districts_raw.split(',').map((d) => d.trim()).filter(Boolean),
    }));
    const done = { preserveScroll: true, onSuccess: cancelZone };
    editingZoneId.value
        ? t.put(route('ai-settings.delivery-zones.update', editingZoneId.value), done)
        : t.post(route('ai-settings.delivery-zones.store'), done);
}

function deleteZone(zone) {
    if (confirm(`¿Eliminar la zona “${zone.zone_name}”?`)) {
        router.delete(route('ai-settings.delivery-zones.destroy', zone.id), { preserveScroll: true });
    }
}

const noKey = computed(() => !props.settings?.has_api_key && !props.settings?.env_key_available);
</script>

<template>
    <AuthenticatedLayout title="Configuración de la IA">
        <PageHeader title="Configuración de la IA" description="Motor, personalidad, lectura de audios e imágenes, métodos de pago y tarifario de envíos.">
            <div class="flex items-center gap-3 rounded-lg border border-line bg-surface px-3 py-2">
                <UiSwitch :model-value="settingsForm.is_global_active" label="IA activa" @update:model-value="toggleGlobal" />
            </div>
        </PageHeader>

        <UiAlert v-if="noKey" tone="danger" title="La IA no tiene llave" class="mb-4">Agrega una llave secreta del proveedor en “Motor de IA”: sin ella no puede responder.</UiAlert>

        <div class="mb-4 grid gap-3 sm:grid-cols-3">
            <Link :href="route('ai-prompt.edit')" class="rounded-xl border border-line bg-surface p-4 shadow-card transition-colors hover:border-line-strong">
                <span class="flex items-start gap-3">
                    <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent"><Brain class="h-4 w-4" /></span>
                    <span><span class="block text-sm font-semibold text-fg">Prompt y simulador</span><span class="block text-xs font-normal text-fg-subtle">Edita instrucciones, versiones y prueba conversaciones.</span></span>
                </span>
            </Link>
            <Link :href="route('ai-turns.index')" class="rounded-xl border border-line bg-surface p-4 shadow-card transition-colors hover:border-line-strong">
                <span class="flex items-start gap-3">
                    <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-info-soft text-info"><ScrollText class="h-4 w-4" /></span>
                    <span>
                        <span class="block text-sm font-semibold text-fg">Registro de la IA</span>
                        <span class="block text-xs font-normal text-fg-subtle">Hoy: {{ stats.turns_today }} respuestas<span v-if="stats.errors_today" class="font-medium text-danger"> · {{ stats.errors_today }} con error</span></span>
                    </span>
                </span>
            </Link>
            <div class="flex items-start gap-3 rounded-xl border border-line bg-surface p-4 shadow-card">
                <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-success-soft text-success"><DollarSign class="h-4 w-4" /></span>
                <div class="min-w-0 flex-1">
                    <p class="text-xs font-medium text-fg-subtle">Gasto de la IA este mes</p>
                    <p class="text-lg font-semibold tabular-nums text-fg">{{ usd(spend.month) }}<span v-if="spend.budget" class="text-sm font-normal text-fg-subtle"> de {{ usd(spend.budget) }}</span></p>
                    <div v-if="spend.budget" class="mt-1 h-1.5 overflow-hidden rounded-full bg-subtle">
                        <div class="h-full rounded-full" :class="spend.percent >= 100 ? 'bg-danger' : spend.percent >= spend.alert_percent ? 'bg-warning' : 'bg-success'" :style="{ width: Math.min(100, spend.percent) + '%' }" />
                    </div>
                    <p class="mt-1 text-2xs text-fg-subtle">Hoy {{ usd(spend.today, 4) }}<span v-if="spend.cache_hit !== null"> · {{ spend.cache_hit }}% leído de caché</span></p>
                </div>
            </div>
        </div>

        <UiTabs v-model="activeTab" :options="tabs" variant="underline" class="mb-4" />

        <!-- Motor -->
        <UiCard v-if="activeTab === 'engine'">
            <form id="engine-form" class="space-y-6" @submit.prevent="saveEngine">
                <div class="grid gap-4 sm:grid-cols-3">
                    <UiField label="Proveedor"><UiSelect :model-value="engineForm.provider" :options="providerOptions" @update:model-value="pickProvider" /></UiField>
                    <UiField label="Modelo" :error="engineForm.errors.model"
                        :hint="listPrice ? `Lista: US$ ${listPrice[0]} entrada · US$ ${listPrice[1]} salida por millón` : ''">
                        <UiSelect :model-value="modelChoice" :options="modelSelectOptions" @update:model-value="pickModel" />
                        <UiInput v-if="modelChoice === CUSTOM" v-model="engineForm.model" class="mt-2 font-mono" placeholder="nombre-del-modelo" />
                    </UiField>
                    <UiField label="Llave secreta (API key)" :error="engineForm.errors.api_key">
                        <UiInput v-model="engineForm.api_key" type="password" autocomplete="new-password" class="font-mono" :error="noKey"
                            :placeholder="providerChanged ? 'Pega la llave de este proveedor' : settings.has_api_key ? '•••••••• guardada (vacío = no cambiar)' : (settings.env_key_available ? 'Usando la del servidor (.env)' : 'Pega aquí tu llave')" />
                    </UiField>
                </div>

                <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                    <UiField v-if="isClaude5" label="Esfuerzo de razonamiento" hint="Bajo basta para atender chats.">
                        <UiSelect v-model="engineForm.ai_effort" :options="effortOptions" />
                    </UiField>
                    <UiField v-else-if="!isModernGemini" label="Creatividad (0 a 1.5)"><UiInput v-model.number="engineForm.temperature" type="number" step="0.05" min="0" max="1.5" /></UiField>
                    <UiField label="Espera para agrupar (s)"><UiInput v-model.number="engineForm.debounce_seconds" type="number" min="0" max="60" /></UiField>
                    <UiField label="Límite de mensajes de la IA"><UiInput v-model.number="engineForm.max_ai_replies" type="number" min="1" max="200" placeholder="Sin límite" /></UiField>
                    <UiField label="Mensajes de historial"><UiInput v-model.number="engineForm.history_messages" type="number" min="4" max="60" /></UiField>
                    <UiField label="Largo máximo (tokens)"><UiInput v-model.number="engineForm.max_output_tokens" type="number" min="100" max="4000" /></UiField>
                    <UiField label="Llave para audios (OpenAI o Groq)">
                        <UiInput v-model="engineForm.transcription_api_key" type="password" autocomplete="new-password" class="font-mono" :placeholder="settings.has_transcription_api_key ? '•••••••• guardada' : 'Opcional'" />
                    </UiField>
                </div>
                <p class="-mt-3 text-xs text-fg-subtle">La espera para agrupar junta los mensajes seguidos del cliente (“hola”, “quiero”, “precio”) y responde una sola vez. El límite cuenta solo los mensajes de la IA desde la última intervención de un asesor.</p>

                <div id="motor" class="space-y-3 border-t border-line pt-5">
                    <div>
                        <h3 class="text-sm font-semibold text-fg">Tope de gasto mensual</h3>
                        <p class="text-xs text-fg-subtle">Se avisa al equipo al pasar el porcentaje elegido y otra vez al llegar al tope. El mes se cuenta en hora de Lima.</p>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <UiField label="Tope del mes (US$)" :error="engineForm.errors.monthly_budget">
                            <UiInput v-model.number="engineForm.monthly_budget" type="number" step="1" min="0" placeholder="Sin tope" />
                        </UiField>
                        <UiField label="Avisar al llegar al (%)" :error="engineForm.errors.budget_alert_percent">
                            <UiInput v-model.number="engineForm.budget_alert_percent" type="number" min="10" max="99" />
                        </UiField>
                        <UiField label="Al llegar al tope"><UiSelect v-model="engineForm.budget_action" :options="budgetActionOptions" /></UiField>
                    </div>
                    <p v-if="spend.budget" class="text-xs text-fg-subtle">Al ritmo actual el mes cerraría en unos {{ usd(spend.projected) }}.</p>
                </div>

                <details class="rounded-lg border border-line p-4">
                    <summary class="cursor-pointer text-sm font-semibold text-fg">Precios para calcular el gasto</summary>
                    <p class="mt-2 text-xs text-fg-subtle">En 0 o vacío se usan los precios de lista del modelo<span v-if="settings.effective_prices"> (hoy: entrada {{ settings.effective_prices.input }}, salida {{ settings.effective_prices.output }}, caché leída {{ settings.effective_prices.cache_read }}, caché escrita {{ settings.effective_prices.cache_write }} US$ por millón)</span>. Cámbialos solo si tu proveedor te cobra otro precio.</p>
                    <div class="mt-3 grid grid-cols-2 gap-4 sm:grid-cols-4">
                        <UiField label="Entrada"><UiInput v-model.number="engineForm.price_input_per_million" type="number" step="0.0001" min="0" /></UiField>
                        <UiField label="Salida"><UiInput v-model.number="engineForm.price_output_per_million" type="number" step="0.0001" min="0" /></UiField>
                        <UiField label="Caché leída"><UiInput v-model.number="engineForm.price_cache_read_per_million" type="number" step="0.0001" min="0" placeholder="Lista" /></UiField>
                        <UiField label="Caché escrita"><UiInput v-model.number="engineForm.price_cache_write_per_million" type="number" step="0.0001" min="0" placeholder="Lista" /></UiField>
                    </div>
                </details>

                <div class="space-y-3 border-t border-line pt-5">
                    <h3 class="text-sm font-semibold text-fg">Mensajes automáticos del sistema</h3>
                    <UiField v-for="(label, key) in systemMessageLabels" :key="key" :label="label">
                        <UiTextarea v-model="engineForm.system_messages[key]" rows="2" :placeholder="defaultSystemMessages[key]" />
                    </UiField>
                </div>

                <UiAlert v-if="Object.keys(engineForm.errors).length" tone="danger">
                    <p v-for="(error, field) in engineForm.errors" :key="field">{{ error }}</p>
                </UiAlert>
            </form>
            <template #footer>
                <UiButton :icon="PlugZap" :loading="testing" @click="testEngine">Probar conexión</UiButton>
                <UiButton type="submit" form="engine-form" variant="primary" :loading="engineForm.processing">Guardar motor</UiButton>
            </template>
        </UiCard>

        <!-- Identidad -->
        <UiCard v-if="activeTab === 'personality'">
            <form id="identity-form" class="space-y-5" @submit.prevent="saveSettings">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <UiField label="Nombre del negocio"><UiInput v-model="settingsForm.business_name" placeholder="Ej.: Donguando" /></UiField>
                    <UiField label="Nombre del bot"><UiInput v-model="settingsForm.bot_name" /></UiField>
                    <UiField label="Rol"><UiInput v-model="settingsForm.bot_role" /></UiField>
                    <UiField label="Tono"><UiSelect v-model="settingsForm.tone" :options="toneOptions" /></UiField>
                </div>

                <UiField label="Palabras que derivan a un asesor" hint="Separadas por coma. Se buscan como palabras completas, sin importar mayúsculas ni tildes.">
                    <UiInput v-model="settingsForm.handoff_keywords_raw" />
                </UiField>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-lg border border-line p-3"><UiSwitch v-model="settingsForm.read_audio_enabled" label="Transcribir notas de voz" description="Necesita una llave de OpenAI (Whisper)." /></div>
                    <div class="rounded-lg border border-line p-3"><UiSwitch v-model="settingsForm.read_images_enabled" label="Leer imágenes" description="Comprobantes de pago y fotos de productos." /></div>
                </div>

                <p class="text-xs text-fg-subtle">
                    <Sparkles class="mr-1 inline h-3.5 w-3.5 text-accent" />Las instrucciones del negocio (cómo vender, políticas, preguntas frecuentes) se editan en
                    <a :href="route('ai-prompt.edit')" class="ui-link">Prompt y simulador</a>.
                </p>
            </form>
            <template #footer>
                <UiButton type="submit" form="identity-form" variant="primary" :loading="settingsForm.processing">Guardar cambios</UiButton>
            </template>
        </UiCard>

        <!-- Pagos -->
        <div v-if="activeTab === 'payments'" class="space-y-4">
            <UiCard :title="editingPaymentId ? 'Editar método de pago' : 'Nuevo método de pago'">
                <template v-if="editingPaymentId" #actions>
                    <UiButton size="xs" variant="ghost" :icon="X" @click="cancelEditPayment">Cancelar</UiButton>
                </template>
                <form id="payment-form" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="submitPayment">
                    <UiField label="Tipo"><UiSelect v-model="paymentForm.type" :options="paymentTypes" /></UiField>
                    <UiField label="Nombre visible" :error="paymentForm.errors.title" required><UiInput v-model="paymentForm.title" placeholder="Ej.: Yape oficial" required /></UiField>
                    <UiField label="Celular o número de cuenta" :error="paymentForm.errors.account_number"><UiInput v-model="paymentForm.account_number" class="font-mono" placeholder="987654321" /></UiField>
                    <UiField label="Imagen QR (opcional)" :error="paymentForm.errors.qr_image">
                        <input ref="qrInput" type="file" accept="image/*" class="ui-input py-1.5 text-xs file:mr-2 file:rounded-md file:border-0 file:bg-subtle file:px-2 file:py-1 file:text-xs file:text-fg" @input="paymentForm.qr_image = $event.target.files[0]" />
                    </UiField>
                    <UiField label="Titular" class="sm:col-span-2 lg:col-span-1"><UiInput v-model="paymentForm.account_holder" placeholder="Titular de la cuenta" /></UiField>
                    <UiField label="Instrucciones para la IA (opcional)" class="sm:col-span-2 lg:col-span-3">
                        <UiInput v-model="paymentForm.instructions" placeholder="Ej.: Indicar el nombre del cliente en el mensaje del Yape" />
                    </UiField>
                </form>
                <template #footer>
                    <UiButton type="submit" form="payment-form" variant="primary" :icon="editingPaymentId ? null : Plus" :loading="paymentForm.processing">
                        {{ editingPaymentId ? 'Guardar cambios' : 'Agregar método' }}
                    </UiButton>
                </template>
            </UiCard>

            <UiCard title="Métodos que ofrece la IA">
                <UiEmpty v-if="!paymentMethods.length" :icon="CreditCard" title="Aún no hay métodos de pago" compact />
                <div v-else class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="method in paymentMethods" :key="method.id" :class="['flex flex-col justify-between gap-3 rounded-lg border p-4', editingPaymentId === method.id ? 'border-primary ring-2 ring-primary/20' : 'border-line', !method.is_active && 'opacity-60']">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <UiBadge tone="primary" size="xs">{{ typeLabel(method.type) }}</UiBadge>
                                <p class="mt-2 font-medium text-fg">{{ method.title }}</p>
                                <p class="font-mono text-xs text-fg-subtle">{{ method.account_number || 'Sin número registrado' }}</p>
                                <p v-if="method.account_holder" class="text-xs text-fg-subtle">{{ method.account_holder }}</p>
                            </div>
                            <img v-if="method.qr_image" :src="method.qr_url" alt="QR" class="h-16 w-16 shrink-0 rounded-md border border-line bg-white object-contain p-1" />
                        </div>
                        <div class="flex items-center justify-between border-t border-line pt-3">
                            <UiSwitch :model-value="!!method.is_active" size="sm" :label="method.is_active ? 'Activo' : 'Inactivo'" @update:model-value="togglePaymentActive(method)" />
                            <div class="flex gap-1">
                                <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openEditPayment(method)" />
                                <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deletePaymentMethod(method)" />
                            </div>
                        </div>
                    </div>
                </div>
            </UiCard>
        </div>

        <!-- Delivery -->
        <div v-if="activeTab === 'delivery'" class="space-y-4">
            <UiCard :title="editingZoneId ? 'Editar zona' : 'Nueva zona de delivery'">
                <template v-if="editingZoneId" #actions>
                    <UiButton size="xs" variant="ghost" :icon="X" @click="cancelZone">Cancelar</UiButton>
                </template>
                <form id="zone-form" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="submitZone">
                    <UiField label="Nombre de la zona" :error="zoneForm.errors.zone_name" required><UiInput v-model="zoneForm.zone_name" placeholder="Ej.: Cono Este" required /></UiField>
                    <UiField label="Distritos (separados por coma)" :error="zoneForm.errors.districts" required class="sm:col-span-2"><UiInput v-model="zoneForm.districts_raw" placeholder="SJL, Ate, Santa Anita" required /></UiField>
                    <UiField label="Costo (S/)" :error="zoneForm.errors.cost" required><UiInput v-model.number="zoneForm.cost" type="number" step="0.5" min="0" required /></UiField>
                    <UiField label="Gratis desde (S/)" :error="zoneForm.errors.free_shipping_min_amount"><UiInput v-model.number="zoneForm.free_shipping_min_amount" type="number" step="0.5" min="0" placeholder="Opcional" /></UiField>
                    <UiField label="Tiempo estimado" :error="zoneForm.errors.estimated_time" class="sm:col-span-2"><UiInput v-model="zoneForm.estimated_time" required /></UiField>
                </form>
                <template #footer>
                    <UiButton type="submit" form="zone-form" variant="primary" :icon="editingZoneId ? null : Plus" :loading="zoneForm.processing">{{ editingZoneId ? 'Guardar cambios' : 'Agregar zona' }}</UiButton>
                </template>
            </UiCard>

            <UiCard title="Tarifario de delivery" flush>
                <UiEmpty v-if="!deliveryZones.length" :icon="Truck" title="Aún no hay zonas" description="Sin zonas la IA no puede cotizar el envío." compact />
                <UiTable v-else min-width="640px">
                    <thead>
                        <tr><th>Zona</th><th>Distritos</th><th class="text-right">Costo</th><th>Tiempo</th><th class="w-20"></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="zone in deliveryZones" :key="zone.id">
                            <td class="font-medium text-fg">{{ zone.zone_name }}</td>
                            <td class="text-fg-muted">{{ zone.districts ? zone.districts.join(', ') : '' }}</td>
                            <td class="whitespace-nowrap text-right tabular-nums text-fg">
                                {{ money(zone.cost) }}
                                <span v-if="zone.free_shipping_min_amount" class="block text-2xs text-fg-subtle">gratis desde {{ money(zone.free_shipping_min_amount) }}</span>
                            </td>
                            <td class="text-fg-subtle">{{ zone.estimated_time || '24 a 48 horas' }}</td>
                            <td class="text-right">
                                <div class="inline-flex gap-1">
                                    <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="editZone(zone)" />
                                    <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deleteZone(zone)" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </UiTable>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
