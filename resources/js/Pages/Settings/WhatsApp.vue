<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Copy, PlugZap, Webhook } from 'lucide-vue-next';
import { PageHeader, UiBadge, UiButton, UiCard, UiField, UiInput } from '@/Components/ui';

const props = defineProps({
    account: Object,
    usingEnvFallback: Boolean,
    webhookUrl: String,
    suggestedVerifyToken: String,
    webhookStats: Object,
});

const form = useForm({
    name: props.account?.name ?? 'Principal',
    phone_number_id: props.account?.phone_number_id ?? '',
    business_account_id: props.account?.business_account_id ?? '',
    app_id: props.account?.app_id ?? '',
    graph_version: props.account?.graph_version ?? 'v21.0',
    access_token: '',
    app_secret: '',
    verify_token: props.account?.verify_token ?? props.suggestedVerifyToken,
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

            <UiCard title="Configura el webhook en Meta" description="Meta for Developers → tu app → WhatsApp → Configuración → Webhook. Suscríbete al campo messages.">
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

            <UiCard title="Credenciales">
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
