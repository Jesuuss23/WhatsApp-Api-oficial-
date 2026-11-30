<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';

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
</script>

<template>
    <Head title="Conexión WhatsApp" />

    <AuthenticatedLayout>
        <div class="py-6 sm:py-8 bg-gray-50/50 min-h-screen">
            <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

                <div>
                    <h1 class="text-xl font-bold text-gray-900 tracking-tight">Conexión WhatsApp</h1>
                    <p class="text-sm text-gray-500 mt-1">
                        Credenciales de la WhatsApp Cloud API de Meta. Se guardan cifradas y puedes cambiarlas sin reiniciar el sistema.
                    </p>
                </div>

                <!-- Estado -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div class="bg-white rounded-2xl border border-gray-100 p-5 shadow-2xs md:col-span-2">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">Estado</p>
                                <template v-if="account?.last_verified_at && !account?.last_error">
                                    <p class="mt-1 text-base font-bold text-emerald-700">● Conectado</p>
                                    <p class="text-sm text-gray-600 mt-1">
                                        {{ account.verified_name }} · {{ account.display_phone_number }}
                                    </p>
                                    <p class="text-xs text-gray-400 mt-1">Verificado {{ account.last_verified_at }}</p>
                                </template>
                                <template v-else-if="account?.last_error">
                                    <p class="mt-1 text-base font-bold text-red-700">● Error de conexión</p>
                                    <p class="text-sm text-red-600 mt-1">{{ account.last_error }}</p>
                                </template>
                                <template v-else-if="account">
                                    <p class="mt-1 text-base font-bold text-amber-600">● Sin verificar</p>
                                    <p class="text-sm text-gray-500 mt-1">Guarda y pulsa "Probar conexión".</p>
                                </template>
                                <template v-else>
                                    <p class="mt-1 text-base font-bold text-gray-700">● No configurado</p>
                                    <p v-if="usingEnvFallback" class="text-sm text-gray-500 mt-1">
                                        Por ahora se usan las variables WHATSAPP_* del archivo .env.
                                    </p>
                                </template>
                            </div>
                            <button v-if="account" type="button" @click="test" :disabled="testing"
                                    class="shrink-0 px-4 py-2 text-sm font-semibold rounded-xl border border-gray-200 bg-white hover:bg-gray-50 disabled:opacity-50">
                                {{ testing ? 'Probando…' : 'Probar conexión' }}
                            </button>
                        </div>
                        <div v-if="account?.quality_rating || account?.messaging_limit" class="mt-4 flex flex-wrap gap-2 text-xs">
                            <span v-if="account.quality_rating" class="px-2.5 py-1 rounded-lg bg-gray-100 text-gray-700">
                                Calidad: <strong>{{ qualityLabel[account.quality_rating] ?? account.quality_rating }}</strong>
                            </span>
                            <span v-if="account.messaging_limit" class="px-2.5 py-1 rounded-lg bg-gray-100 text-gray-700">
                                Límite: <strong>{{ account.messaging_limit }}</strong>
                            </span>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl border border-gray-100 p-5 shadow-2xs">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">Webhook</p>
                        <p class="mt-1 text-sm text-gray-700">
                            Último evento: <strong>{{ account?.last_webhook_at ?? 'nunca' }}</strong>
                        </p>
                        <p class="text-xs text-gray-500 mt-2">
                            En cola: {{ webhookStats.pending }} · Con error: <span :class="webhookStats.failed ? 'text-red-600 font-semibold' : ''">{{ webhookStats.failed }}</span>
                        </p>
                    </div>
                </div>

                <!-- Datos para Meta -->
                <div class="bg-white rounded-2xl border border-gray-100 p-5 shadow-2xs space-y-3">
                    <h2 class="text-sm font-bold text-gray-900">Configura el webhook en Meta</h2>
                    <p class="text-xs text-gray-500">Meta for Developers → tu app → WhatsApp → Configuración → Webhook. Suscríbete al campo <code>messages</code>.</p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-sm">
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">URL de devolución de llamada</label>
                            <div class="flex gap-2">
                                <input :value="webhookUrl" readonly class="flex-1 min-w-0 rounded-xl border-gray-200 bg-gray-50 text-xs font-mono" />
                                <button type="button" @click="copy(webhookUrl, 'url')" class="px-3 rounded-xl bg-gray-100 hover:bg-gray-200 text-xs font-semibold">
                                    {{ copied === 'url' ? '¡Copiado!' : 'Copiar' }}
                                </button>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Token de verificación</label>
                            <div class="flex gap-2">
                                <input :value="form.verify_token" readonly class="flex-1 min-w-0 rounded-xl border-gray-200 bg-gray-50 text-xs font-mono" />
                                <button type="button" @click="copy(form.verify_token, 'token')" class="px-3 rounded-xl bg-gray-100 hover:bg-gray-200 text-xs font-semibold">
                                    {{ copied === 'token' ? '¡Copiado!' : 'Copiar' }}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Formulario -->
                <form @submit.prevent="save" class="bg-white rounded-2xl border border-gray-100 p-5 shadow-2xs space-y-5">
                    <h2 class="text-sm font-bold text-gray-900">Credenciales</h2>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Nombre de la conexión</label>
                            <input v-model="form.name" type="text" class="w-full rounded-xl border-gray-200" />
                            <p v-if="form.errors.name" class="mt-1 text-xs text-red-600">{{ form.errors.name }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Versión de Graph API</label>
                            <input v-model="form.graph_version" type="text" placeholder="v21.0" class="w-full rounded-xl border-gray-200 font-mono" />
                            <p v-if="form.errors.graph_version" class="mt-1 text-xs text-red-600">{{ form.errors.graph_version }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Phone Number ID</label>
                            <input v-model="form.phone_number_id" type="text" inputmode="numeric" class="w-full rounded-xl border-gray-200 font-mono" />
                            <p v-if="form.errors.phone_number_id" class="mt-1 text-xs text-red-600">{{ form.errors.phone_number_id }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">WhatsApp Business Account ID</label>
                            <input v-model="form.business_account_id" type="text" inputmode="numeric" class="w-full rounded-xl border-gray-200 font-mono" />
                            <p v-if="form.errors.business_account_id" class="mt-1 text-xs text-red-600">{{ form.errors.business_account_id }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">App ID (opcional)</label>
                            <input v-model="form.app_id" type="text" inputmode="numeric" class="w-full rounded-xl border-gray-200 font-mono" />
                            <p v-if="form.errors.app_id" class="mt-1 text-xs text-red-600">{{ form.errors.app_id }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Token de verificación del webhook</label>
                            <input v-model="form.verify_token" type="text" autocomplete="off" class="w-full rounded-xl border-gray-200 font-mono" />
                            <p v-if="form.errors.verify_token" class="mt-1 text-xs text-red-600">{{ form.errors.verify_token }}</p>
                        </div>
                        <div class="md:col-span-2">
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Token de acceso permanente</label>
                            <input v-model="form.access_token" type="password" autocomplete="new-password"
                                   :placeholder="account?.access_token_masked ? `Guardado ${account.access_token_masked} · déjalo vacío para conservarlo` : 'Token de usuario del sistema'"
                                   class="w-full rounded-xl border-gray-200 font-mono" />
                            <p class="mt-1 text-xs text-gray-400">Créalo con un usuario del sistema en Business Manager para que no venza.</p>
                            <p v-if="form.errors.access_token" class="mt-1 text-xs text-red-600">{{ form.errors.access_token }}</p>
                        </div>
                        <div class="md:col-span-2">
                            <label class="block text-xs font-semibold text-gray-600 mb-1">App Secret (clave secreta de la app)</label>
                            <input v-model="form.app_secret" type="password" autocomplete="new-password"
                                   :placeholder="account?.app_secret_masked ? `Guardado ${account.app_secret_masked} · déjalo vacío para conservarlo` : 'Configuración de la app → Básica → Clave secreta'"
                                   class="w-full rounded-xl border-gray-200 font-mono" />
                            <p class="mt-1 text-xs text-gray-400">Se usa para comprobar que cada webhook viene realmente de Meta.</p>
                            <p v-if="form.errors.app_secret" class="mt-1 text-xs text-red-600">{{ form.errors.app_secret }}</p>
                        </div>
                    </div>

                    <div class="flex justify-end pt-2 border-t border-gray-100">
                        <button type="submit" :disabled="form.processing"
                                class="px-5 py-2.5 text-sm font-semibold rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white disabled:opacity-50">
                            {{ form.processing ? 'Guardando…' : 'Guardar conexión' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
