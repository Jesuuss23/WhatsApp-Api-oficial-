<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Copy, Pause, Pencil, Phone, Play, PlugZap, Plus, Webhook } from 'lucide-vue-next';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiField, UiInput, UiModal } from '@/Components/ui';

const props = defineProps({
    account: Object,
    usingEnvFallback: Boolean,
    webhookUrl: String,
    webhookVerifyToken: String,
    webhookStats: Object,
    lines: { type: Array, default: () => [] },
    webhookDiagnostics: { type: Object, default: () => ({}) },
});

const form = useForm({
    name: props.account?.name ?? 'Principal',
    phone_number_id: props.account?.phone_number_id ?? '',
    business_account_id: props.account?.business_account_id ?? '',
    app_id: props.account?.app_id ?? '',
    graph_version: props.account?.graph_version ?? 'v21.0',
    access_token: '',
    app_secret: '',
    verify_token: props.account?.verify_token || props.webhookVerifyToken,
});

const testing = ref(false);
const copied = ref('');

function save() {
    if (form.processing) return;
    form.put(route('settings.whatsapp.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset('access_token', 'app_secret'),
    });
}

function test() {
    if (testing.value) return;
    testing.value = true;
    router.post(route('settings.whatsapp.test'), {}, {
        preserveScroll: true,
        onFinish: () => (testing.value = false),
    });
}

async function copy(value, key) {
    try {
        await navigator.clipboard.writeText(value);
        copied.value = key;
        setTimeout(() => (copied.value = ''), 1500);
    } catch {
        /* sin permisos de portapapeles */
    }
}

// ---------------------------------------------------------------------
// Otros números
// ---------------------------------------------------------------------
const editingLine = ref(null); // {} = nuevo
const lineForm = useForm({ name: '', phone_number_id: '', business_account_id: '', access_token: '', app_secret: '' });
function openLine(line = null) {
    editingLine.value = line ?? {};
    lineForm.defaults({ name: line?.name ?? '', phone_number_id: line?.phone_number_id ?? '', business_account_id: line?.business_account_id ?? '', access_token: '', app_secret: '' });
    lineForm.reset();
    lineForm.clearErrors();
}
function saveLine() {
    const opts = { preserveScroll: true, onSuccess: () => (editingLine.value = null) };
    editingLine.value?.id
        ? lineForm.put(route('settings.whatsapp.lines.update', editingLine.value.id), opts)
        : lineForm.post(route('settings.whatsapp.lines.store'), opts);
}
const busyLine = ref(null);
function lineAction(line, action) {
    busyLine.value = `${line.id}-${action}`;
    router.post(route(`settings.whatsapp.lines.${action}`, line.id), {}, { preserveScroll: true, onFinish: () => (busyLine.value = null) });
}

const qualityLabel = { GREEN: 'Alta', YELLOW: 'Media', RED: 'Baja' };
const qualityTone = { GREEN: 'success', YELLOW: 'warning', RED: 'danger' };
</script>

<template>
    <AuthenticatedLayout title="Conexión WhatsApp">
        <PageHeader title="Conexión WhatsApp" description="Credenciales de la WhatsApp Cloud API de Meta. Se guardan cifradas y puedes cambiarlas sin reiniciar el sistema." />

        <div class="mx-auto max-w-5xl space-y-4">
            <div class="grid gap-4 md:grid-cols-3">
                <UiCard class="md:col-span-2">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="text-xs font-medium text-fg-subtle">Estado</p>
                            <template v-if="account?.last_verified_at && !account?.last_error">
                                <UiBadge tone="success" dot class="mt-1">Conectado</UiBadge>
                                <p class="mt-2 text-sm text-fg">{{ account.verified_name }} · {{ account.display_phone_number }}</p>
                                <p class="text-xs text-fg-subtle">Verificado {{ account.last_verified_at }}</p>
                            </template>
                            <template v-else-if="account?.last_error">
                                <UiBadge tone="danger" dot class="mt-1">Error de conexión</UiBadge>
                                <p class="mt-2 text-sm text-danger">{{ account.last_error }}</p>
                            </template>
                            <template v-else-if="account">
                                <UiBadge tone="warning" dot class="mt-1">Sin verificar</UiBadge>
                                <p class="mt-2 text-sm text-fg-muted">Guarda y pulsa “Probar conexión”.</p>
                            </template>
                            <template v-else>
                                <UiBadge dot class="mt-1">No configurado</UiBadge>
                                <p v-if="usingEnvFallback" class="mt-2 text-sm text-fg-muted">Por ahora se usan las variables WHATSAPP_* del archivo .env.</p>
                            </template>
                        </div>
                        <UiButton v-if="account" :icon="PlugZap" :loading="testing" @click="test">Probar conexión</UiButton>
                    </div>
                    <div v-if="account?.quality_rating || account?.messaging_limit" class="mt-4 flex flex-wrap gap-2">
                        <UiBadge v-if="account.quality_rating" :tone="qualityTone[account.quality_rating] ?? 'neutral'">Calidad: {{ qualityLabel[account.quality_rating] ?? account.quality_rating }}</UiBadge>
                        <UiBadge v-if="account.messaging_limit">Límite: {{ account.messaging_limit }}</UiBadge>
                    </div>
                </UiCard>

                <UiCard>
                    <p class="flex items-center gap-1.5 text-xs font-medium text-fg-subtle"><Webhook class="h-3.5 w-3.5" /> Webhook</p>
                    <p class="mt-2 text-sm text-fg">Último evento: <strong>{{ account?.last_webhook_at ?? 'nunca' }}</strong></p>
                    <p class="mt-2 text-xs text-fg-subtle">
                        En cola: {{ webhookStats.pending }} · Con error: <span :class="webhookStats.failed ? 'font-semibold text-danger' : ''">{{ webhookStats.failed }}</span>
                    </p>
                </UiCard>
            </div>

            <UiCard title="Configura el webhook en Meta" description="Meta for Developers → tu app → WhatsApp → Configuración → Webhook. Copia este token en Meta (no el token de acceso) y guarda la conexión antes de verificar. Suscríbete al campo messages.">
                <div class="grid gap-4 md:grid-cols-2">
                    <UiField label="URL de devolución de llamada">
                        <div class="flex gap-2">
                            <UiInput :model-value="webhookUrl" readonly class="min-w-0 flex-1 font-mono" />
                            <UiButton :icon="Copy" @click="copy(webhookUrl, 'url')">{{ copied === 'url' ? 'Copiado' : 'Copiar' }}</UiButton>
                        </div>
                    </UiField>
                    <UiField label="Token de verificación">
                        <div class="flex gap-2">
                            <UiInput :model-value="form.verify_token" readonly class="min-w-0 flex-1 font-mono" />
                            <UiButton :icon="Copy" @click="copy(form.verify_token, 'token')">{{ copied === 'token' ? 'Copiado' : 'Copiar' }}</UiButton>
                        </div>
                    </UiField>
                </div>
            </UiCard>

            <UiCard title="Otros números" description="Si tienes más de un número de WhatsApp Business, cada chat se responde por el número al que escribió el cliente." flush>
                <template #actions>
                    <UiButton size="sm" :icon="Plus" :disabled="!account" @click="openLine()">Agregar número</UiButton>
                </template>
                <div v-if="webhookDiagnostics?.rejected || webhookDiagnostics?.unknown" class="space-y-2 px-4 pt-4">
                    <UiAlert v-if="webhookDiagnostics.rejected" tone="danger">
                        Meta envió {{ webhookDiagnostics.rejected.count }} aviso(s) con una firma que no coincide con ningún App Secret guardado
                        (números {{ webhookDiagnostics.rejected.phone_ids.join(', ') || 'sin identificar' }}). Ese número está en otra app de Meta: edita la línea y guarda su App Secret.
                    </UiAlert>
                    <UiAlert v-if="webhookDiagnostics.unknown" tone="warning">
                        Llegan mensajes para el Phone Number ID {{ webhookDiagnostics.unknown.phone_ids.join(', ') }}, que no está conectado o está pausado. Agrégalo como número o actívalo.
                    </UiAlert>
                </div>
                <p v-if="!lines.length" class="px-4 py-5 text-sm text-fg-subtle">
                    Solo usas el número principal. Para sumar otro, regístralo primero en Meta (WhatsApp → Configuración de la API → Agregar número) y copia aquí su Phone Number ID.
                </p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="l in lines" :key="l.id" class="flex flex-wrap items-center gap-3 px-4 py-3">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-info-soft text-info"><Phone class="h-4 w-4" /></span>
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-2 text-sm font-medium text-fg">
                                {{ l.name }}
                                <span v-if="l.display_phone_number" class="font-normal text-fg-muted">{{ l.display_phone_number }}</span>
                                <UiBadge v-if="!l.is_active" tone="neutral">Pausada</UiBadge>
                                <UiBadge v-else-if="l.last_error" tone="danger" dot>Error</UiBadge>
                                <UiBadge v-else-if="l.last_verified_at" tone="success" dot>Conectada</UiBadge>
                                <UiBadge v-else tone="warning" dot>Sin probar</UiBadge>
                            </p>
                            <p class="text-xs text-fg-subtle">
                                ID {{ l.phone_number_id }} · {{ l.own_token ? 'token propio' : 'usa el token de la principal' }} · {{ l.open_chats }} chats abiertos · último mensaje {{ l.last_webhook_at ?? 'nunca' }}
                            </p>
                            <p v-if="l.last_error" class="mt-1 text-xs text-danger">{{ l.last_error }}</p>
                        </div>
                        <div class="flex gap-1">
                            <UiButton size="sm" variant="ghost" :icon="PlugZap" :loading="busyLine === `${l.id}-test`" @click="lineAction(l, 'test')">Probar</UiButton>
                            <UiButton size="sm" variant="ghost" :icon="Pencil" @click="openLine(l)">Editar</UiButton>
                            <UiButton size="sm" variant="ghost" :icon="l.is_active ? Pause : Play" :loading="busyLine === `${l.id}-toggle`" @click="lineAction(l, 'toggle')">{{ l.is_active ? 'Pausar' : 'Activar' }}</UiButton>
                        </div>
                    </li>
                </ul>
            </UiCard>

            <UiModal :show="!!editingLine" :title="editingLine?.id ? `Editar ${editingLine.name}` : 'Agregar número'" description="Si el número está en la misma app y cuenta de Meta que el principal, basta con su Phone Number ID." size="md" @close="editingLine = null">
                <form id="line-form" class="space-y-4" @submit.prevent="saveLine">
                    <UiField label="Nombre" hint="Lo ven los asesores en la bandeja, por ejemplo «Tienda Lima» o «Ventas mayoristas»." :error="lineForm.errors.name" for="line-name">
                        <UiInput id="line-name" v-model="lineForm.name" maxlength="60" />
                    </UiField>
                    <UiField label="Phone Number ID" :error="lineForm.errors.phone_number_id" for="line-pnid">
                        <UiInput id="line-pnid" v-model="lineForm.phone_number_id" inputmode="numeric" class="font-mono" />
                    </UiField>
                    <UiField label="WhatsApp Business Account ID (opcional)" hint="Solo si está en otra cuenta de negocio. Vacío: el de la principal." :error="lineForm.errors.business_account_id" for="line-waba">
                        <UiInput id="line-waba" v-model="lineForm.business_account_id" inputmode="numeric" class="font-mono" />
                    </UiField>
                    <UiField label="App Secret (opcional)" hint="Solo si el número está en otra app de Meta (Configuración de la app → Básica). Sin él, sus mensajes se rechazan por firma." :error="lineForm.errors.app_secret" for="line-secret">
                        <UiInput id="line-secret" v-model="lineForm.app_secret" type="password" autocomplete="new-password" class="font-mono"
                            :placeholder="editingLine?.own_secret ? 'Guardado · vacío para conservarlo' : 'Vacío: usa el de la principal'" />
                    </UiField>
                    <UiField label="Token de acceso (opcional)" hint="Solo si este número no lo maneja el token de la principal." :error="lineForm.errors.access_token" for="line-token">
                        <UiInput id="line-token" v-model="lineForm.access_token" type="password" autocomplete="new-password" class="font-mono"
                            :placeholder="editingLine?.access_token_masked ? `Guardado ${editingLine.access_token_masked} · vacío para conservarlo` : 'Vacío: usa el de la principal'" />
                    </UiField>
                    <UiAlert tone="info">El webhook es el mismo para todos los números: en Meta solo hay que suscribir este número a la app.</UiAlert>
                </form>
                <template #footer>
                    <UiButton @click="editingLine = null">Cancelar</UiButton>
                    <UiButton type="submit" form="line-form" variant="primary" :loading="lineForm.processing">Guardar número</UiButton>
                </template>
            </UiModal>

            <UiCard title="Credenciales del número principal" description="Los demás números usan este token, este App Secret y esta cuenta de negocio si no tienen los suyos.">
                <form id="wa-form" class="grid gap-4 md:grid-cols-2" @submit.prevent="save">
                    <UiField label="Nombre de la conexión" :error="form.errors.name"><UiInput v-model="form.name" :error="form.errors.name" /></UiField>
                    <UiField label="Versión de Graph API" :error="form.errors.graph_version"><UiInput v-model="form.graph_version" placeholder="v21.0" class="font-mono" /></UiField>
                    <UiField label="Phone Number ID" :error="form.errors.phone_number_id"><UiInput v-model="form.phone_number_id" inputmode="numeric" class="font-mono" /></UiField>
                    <UiField label="WhatsApp Business Account ID" :error="form.errors.business_account_id"><UiInput v-model="form.business_account_id" inputmode="numeric" class="font-mono" /></UiField>
                    <UiField label="App ID (opcional)" :error="form.errors.app_id"><UiInput v-model="form.app_id" inputmode="numeric" class="font-mono" /></UiField>
                    <UiField label="Token de verificación del webhook" :error="form.errors.verify_token"><UiInput v-model="form.verify_token" autocomplete="off" class="font-mono" /></UiField>
                    <UiField label="Token de acceso permanente" hint="Créalo con un usuario del sistema en Business Manager para que no venza." :error="form.errors.access_token" class="md:col-span-2">
                        <UiInput v-model="form.access_token" type="password" autocomplete="new-password" class="font-mono"
                            :placeholder="account?.access_token_masked ? `Guardado ${account.access_token_masked} · déjalo vacío para conservarlo` : 'Token de usuario del sistema'" />
                    </UiField>
                    <UiField label="App Secret (clave secreta de la app)" hint="Se usa para comprobar que cada webhook viene realmente de Meta." :error="form.errors.app_secret" class="md:col-span-2">
                        <UiInput v-model="form.app_secret" type="password" autocomplete="new-password" class="font-mono"
                            :placeholder="account?.app_secret_masked ? `Guardado ${account.app_secret_masked} · déjalo vacío para conservarlo` : 'Configuración de la app → Básica → Clave secreta'" />
                    </UiField>
                </form>
                <template #footer>
                    <UiButton type="submit" form="wa-form" variant="primary" :loading="form.processing">Guardar conexión</UiButton>
                </template>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
