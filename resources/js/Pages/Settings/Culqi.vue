<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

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

const input = 'w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 font-mono focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500';
</script>

<template>
    <Head title="Pasarela Culqi" />
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-4xl mx-auto space-y-5 min-h-screen text-xs">
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">💳 Pasarela Culqi</h1>
                    <p class="text-gray-500 mt-0.5">Links de pago con tarjeta, Yape, billeteras y PagoEfectivo.</p>
                </div>
                <span :class="['px-3 py-1.5 rounded-xl font-bold', settings.ready ? (settings.mode === 'live' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800') : 'bg-gray-100 text-gray-600']">
                    {{ settings.ready ? (settings.mode === 'live' ? 'Activa · Producción' : 'Activa · Prueba') : 'Inactiva' }}
                </span>
            </div>

            <form @submit.prevent="save" class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs space-y-5">
                <div class="flex flex-wrap items-center gap-6">
                    <label class="flex items-center gap-2 font-bold text-gray-800">
                        <input type="checkbox" v-model="form.is_enabled" class="rounded h-4 w-4 text-blue-600" /> Activar pagos en línea
                    </label>
                    <div class="flex items-center gap-1 bg-gray-100 rounded-xl p-1 font-bold">
                        <button type="button" @click="form.mode = 'test'" :class="['px-3 py-1.5 rounded-lg', form.mode === 'test' ? 'bg-amber-500 text-white' : 'text-gray-600']">Prueba</button>
                        <button type="button" @click="form.mode = 'live'" :class="['px-3 py-1.5 rounded-lg', form.mode === 'live' ? 'bg-emerald-600 text-white' : 'text-gray-600']">Producción</button>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div :class="['space-y-3 p-4 rounded-xl border', form.mode === 'test' ? 'border-amber-300 bg-amber-50/30' : 'border-gray-100']">
                        <p class="font-bold text-gray-900">Llaves de prueba</p>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Llave pública</label>
                            <input v-model="form.public_key_test" :class="input" placeholder="pk_test_..." />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Llave secreta</label>
                            <input v-model="form.secret_key_test" type="password" autocomplete="new-password" :class="input"
                                   :placeholder="settings.secret_key_test_masked ? settings.secret_key_test_masked + ' (vacío = no cambiar)' : 'sk_test_...'" />
                        </div>
                    </div>
                    <div :class="['space-y-3 p-4 rounded-xl border', form.mode === 'live' ? 'border-emerald-300 bg-emerald-50/30' : 'border-gray-100']">
                        <p class="font-bold text-gray-900">Llaves de producción</p>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Llave pública</label>
                            <input v-model="form.public_key_live" :class="input" placeholder="pk_live_..." />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Llave secreta</label>
                            <input v-model="form.secret_key_live" type="password" autocomplete="new-password" :class="input"
                                   :placeholder="settings.secret_key_live_masked ? settings.secret_key_live_masked + ' (vacío = no cambiar)' : 'sk_live_...'" />
                        </div>
                    </div>
                </div>

                <div>
                    <p class="font-bold text-gray-900 mb-2">Medios que verá el cliente</p>
                    <p class="text-gray-500 mb-2">Marca solo los que tu cuenta de Culqi tiene activos.</p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <label v-for="(label, key) in methods" :key="key" class="flex items-center gap-2 p-2.5 rounded-xl border border-gray-200 bg-gray-50/50">
                            <input type="checkbox" :value="key" v-model="form.enabled_methods" class="rounded h-4 w-4 text-blue-600" /> {{ label }}
                        </label>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Vigencia del link (horas)</label>
                        <input v-model.number="form.link_expiration_hours" type="number" min="1" max="168" :class="input" />
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">RSA ID (opcional)</label>
                        <input v-model="form.rsa_id" :class="input" />
                    </div>
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Llave pública RSA (opcional)</label>
                        <input v-model="form.rsa_public_key" :class="input" :placeholder="settings.has_rsa_public_key ? 'guardada (vacío = no cambiar)' : ''" />
                    </div>
                </div>

                <div v-if="Object.keys(form.errors).length" class="bg-red-50 text-red-700 rounded-xl p-3">
                    <p v-for="(e, f) in form.errors" :key="f">{{ e }}</p>
                </div>

                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" @click="test" :disabled="testing" class="border border-gray-200 hover:bg-gray-50 font-bold px-5 py-2.5 rounded-xl disabled:opacity-50">
                        {{ testing ? 'Probando…' : 'Probar llaves' }}
                    </button>
                    <button type="submit" :disabled="form.processing" class="bg-blue-600 hover:bg-blue-700 text-white font-bold px-5 py-2.5 rounded-xl disabled:opacity-50">Guardar</button>
                </div>
                <p v-if="settings.last_verified_at" class="text-right text-gray-500">Última verificación correcta: {{ settings.last_verified_at }}</p>
                <p v-if="settings.last_error" class="text-right text-red-600">Último error: {{ settings.last_error }}</p>
            </form>

            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs space-y-3">
                <p class="font-bold text-gray-900">Webhook</p>
                <p class="text-gray-600">En CulqiPanel → Eventos → Webhook → Añadir, pega esta URL y marca los eventos de <b>Órdenes</b> (order.status.changed) y <b>Cargos</b>. Cada aviso se verifica consultando a Culqi antes de marcar un pedido como pagado.</p>
                <div class="flex gap-2">
                    <input :value="webhookUrl" readonly :class="input" />
                    <button type="button" @click="copyWebhook" class="shrink-0 border border-gray-200 hover:bg-gray-50 font-bold px-3 rounded-xl">{{ copied ? 'Copiado' : 'Copiar' }}</button>
                </div>
                <div class="flex items-center justify-between text-gray-500">
                    <span>Último aviso recibido: {{ settings.last_webhook_at || 'ninguno todavía' }}</span>
                    <button type="button" @click="rotate" class="text-red-600 font-bold">Generar URL nueva</button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
