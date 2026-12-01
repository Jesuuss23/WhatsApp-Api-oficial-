<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Copy, KeyRound, RefreshCw, ShieldCheck } from 'lucide-vue-next';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiField, UiInput, UiSwitch, UiTabs } from '@/Components/ui';

const props = defineProps({
    settings: Object,
    methods: Object,
    webhookUrl: String,
});

const form = useForm({
    is_enabled: props.settings.is_enabled,
    mode: props.settings.mode,
    public_key_test: props.settings.public_key_test || '',
    secret_key_test: '',
    public_key_live: props.settings.public_key_live || '',
    secret_key_live: '',
    rsa_id: props.settings.rsa_id || '',
    rsa_public_key: '',
    enabled_methods: [...props.settings.enabled_methods],
    link_expiration_hours: props.settings.link_expiration_hours,
});

function save() {
    if (form.mode === 'live' && props.settings.mode !== 'live'
        && !confirm('Vas a pasar a PRODUCCIÓN: los clientes pagarán con dinero real. ¿Continuar?')) {
        return;
    }
    form.put(route('settings.culqi.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset('secret_key_test', 'secret_key_live', 'rsa_public_key'),
    });
}

const testing = ref(false);
function test() {
    testing.value = true;
    router.post(route('settings.culqi.test'), {}, { preserveScroll: true, onFinish: () => (testing.value = false) });
}

function rotate() {
    if (confirm('Se generará una URL nueva y la actual dejará de funcionar. Tendrás que actualizarla en CulqiPanel. ¿Continuar?')) {
        router.post(route('settings.culqi.rotate-webhook'), {}, { preserveScroll: true });
    }
}

const copied = ref(false);
function copyWebhook() {
    navigator.clipboard?.writeText(props.webhookUrl);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
}

const modes = [{ value: 'test', label: 'Prueba' }, { value: 'live', label: 'Producción' }];
</script>

<template>
    <AuthenticatedLayout title="Pasarela Culqi">
        <PageHeader title="Pasarela Culqi" description="Links de pago con tarjeta, Yape, billeteras y PagoEfectivo.">
            <UiBadge :tone="settings.ready ? (settings.mode === 'live' ? 'success' : 'warning') : 'neutral'" dot>
                {{ settings.ready ? (settings.mode === 'live' ? 'Activa · Producción' : 'Activa · Prueba') : 'Inactiva' }}
            </UiBadge>
        </PageHeader>

        <div class="mx-auto max-w-4xl space-y-4">
            <UiCard>
                <form id="culqi-form" class="space-y-6" @submit.prevent="save">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <UiSwitch v-model="form.is_enabled" label="Activar pagos en línea" description="Permite enviar links de pago desde el chat y la IA." />
                        <UiTabs v-model="form.mode" :options="modes" />
                    </div>

                    <div class="grid gap-4 md:grid-cols-2">
                        <fieldset :class="['space-y-3 rounded-lg border p-4', form.mode === 'test' ? 'border-warning/50 bg-warning-soft/30' : 'border-line']">
                            <legend class="px-1 text-sm font-semibold text-fg">Llaves de prueba</legend>
                            <UiField label="Llave pública"><UiInput v-model="form.public_key_test" class="font-mono" placeholder="pk_test_..." /></UiField>
                            <UiField label="Llave secreta">
                                <UiInput v-model="form.secret_key_test" type="password" autocomplete="new-password" class="font-mono"
                                    :placeholder="settings.secret_key_test_masked ? settings.secret_key_test_masked + ' (vacío = no cambiar)' : 'sk_test_...'" />
                            </UiField>
                        </fieldset>
                        <fieldset :class="['space-y-3 rounded-lg border p-4', form.mode === 'live' ? 'border-success/50 bg-success-soft/30' : 'border-line']">
                            <legend class="px-1 text-sm font-semibold text-fg">Llaves de producción</legend>
                            <UiField label="Llave pública"><UiInput v-model="form.public_key_live" class="font-mono" placeholder="pk_live_..." /></UiField>
                            <UiField label="Llave secreta">
                                <UiInput v-model="form.secret_key_live" type="password" autocomplete="new-password" class="font-mono"
                                    :placeholder="settings.secret_key_live_masked ? settings.secret_key_live_masked + ' (vacío = no cambiar)' : 'sk_live_...'" />
                            </UiField>
                        </fieldset>
                    </div>

                    <UiField label="Medios que verá el cliente" hint="Marca solo los que tu cuenta de Culqi tiene activos.">
                        <div class="grid gap-2 sm:grid-cols-2">
                            <div v-for="(label, key) in methods" :key="key" class="rounded-lg border border-line px-3 py-2.5">
                                <UiCheckbox v-model="form.enabled_methods" :value="key" :label="label" />
                            </div>
                        </div>
                    </UiField>

                    <div class="grid gap-4 sm:grid-cols-3">
                        <UiField label="Vigencia del link (horas)"><UiInput v-model.number="form.link_expiration_hours" type="number" min="1" max="168" /></UiField>
                        <UiField label="RSA ID (opcional)"><UiInput v-model="form.rsa_id" class="font-mono" /></UiField>
                        <UiField label="Llave pública RSA (opcional)">
                            <UiInput v-model="form.rsa_public_key" class="font-mono" :placeholder="settings.has_rsa_public_key ? 'guardada (vacío = no cambiar)' : ''" />
                        </UiField>
                    </div>

                    <UiAlert v-if="Object.keys(form.errors).length" tone="danger">
                        <p v-for="(e, f) in form.errors" :key="f">{{ e }}</p>
                    </UiAlert>
                </form>
                <template #footer>
                    <div class="flex w-full flex-wrap items-center justify-between gap-3">
                        <div class="text-xs">
                            <p v-if="settings.last_verified_at" class="flex items-center gap-1 text-fg-subtle"><ShieldCheck class="h-3.5 w-3.5 text-success" /> Verificada: {{ settings.last_verified_at }}</p>
                            <p v-if="settings.last_error" class="text-danger">Último error: {{ settings.last_error }}</p>
                        </div>
                        <div class="flex gap-2">
                            <UiButton :icon="KeyRound" :loading="testing" @click="test">Probar llaves</UiButton>
                            <UiButton type="submit" form="culqi-form" variant="primary" :loading="form.processing">Guardar</UiButton>
                        </div>
                    </div>
                </template>
            </UiCard>

            <UiCard title="Webhook" description="Culqi avisa aquí cuando un cliente paga. Cada aviso se verifica consultando a Culqi antes de marcar el pedido como pagado.">
                <p class="mb-3 text-sm text-fg-muted">En CulqiPanel → Eventos → Webhook → Añadir, pega esta URL y marca los eventos de <strong>Órdenes</strong> (order.status.changed) y <strong>Cargos</strong>.</p>
                <div class="flex gap-2">
                    <UiInput :model-value="webhookUrl" readonly class="flex-1 font-mono" />
                    <UiButton :icon="Copy" @click="copyWebhook">{{ copied ? 'Copiado' : 'Copiar' }}</UiButton>
                </div>
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs text-fg-subtle">
                    <span>Último aviso recibido: {{ settings.last_webhook_at || 'ninguno todavía' }}</span>
                    <UiButton size="xs" variant="danger-soft" :icon="RefreshCw" @click="rotate">Generar URL nueva</UiButton>
                </div>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
