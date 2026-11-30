<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    rules: Array,
    roles: Array,
    users: Array,
    channels: Object,
    severities: Array,
    settings: Object,
    health: Object,
    lastHealthAt: String,
    mailConfigured: Boolean,
});

const form = useForm({
    rules: props.rules.map((r) => ({ ...r, roles: [...r.roles], user_ids: [...r.user_ids], channels: [...r.channels] })),
    settings: { ...props.settings },
});

const expanded = ref(null);

function toggle(list, value) {
    const i = list.indexOf(value);
    i === -1 ? list.push(value) : list.splice(i, 1);
}

function save() {
    form.put(route('settings.alerts.update'), { preserveScroll: true });
}

const testing = ref(false);
function test() {
    testing.value = true;
    router.post(route('settings.alerts.test'), {}, { preserveScroll: true, onFinish: () => (testing.value = false) });
}

const checking = ref(false);
function runHealth() {
    checking.value = true;
    router.post(route('settings.alerts.health'), {}, { preserveScroll: true, onFinish: () => (checking.value = false) });
}

const healthLabels = { whatsapp: 'Token de WhatsApp', webhook: 'Eventos de WhatsApp', queue: 'Cola de trabajos', culqi: 'Llaves de Culqi' };
const healthStyle = {
    ok: ['✓', 'bg-emerald-100 text-emerald-800'],
    warn: ['!', 'bg-amber-100 text-amber-800'],
    fail: ['✕', 'bg-red-100 text-red-700'],
};
const severityStyle = { critica: 'text-red-700', alta: 'text-orange-700', media: 'text-blue-700', baja: 'text-slate-500' };
const input = 'w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500';
const userName = (id) => props.users.find((u) => u.id === id)?.name ?? `#${id}`;
</script>

<template>
    <Head title="Reglas de alertas" />
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-5xl mx-auto space-y-5 min-h-screen text-xs">
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">🔔 Reglas de alertas</h1>
                    <p class="text-gray-500 mt-0.5">Quién recibe cada aviso y por qué canal. El Administrador recibe todas.</p>
                </div>
                <button @click="test" :disabled="testing" class="border border-gray-200 hover:bg-gray-50 font-bold px-3 py-2 rounded-xl disabled:opacity-50">
                    {{ testing ? 'Enviando…' : 'Enviarme una alerta de prueba' }}
                </button>
            </div>

            <!-- Monitor de salud -->
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs space-y-3">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <p class="font-bold text-gray-900">Estado del sistema</p>
                        <p class="text-gray-500">Se revisa solo cada 5 minutos. Última revisión: {{ lastHealthAt || 'todavía no' }}.</p>
                    </div>
                    <button @click="runHealth" :disabled="checking" class="border border-gray-200 hover:bg-gray-50 font-bold px-3 py-2 rounded-xl disabled:opacity-50">
                        {{ checking ? 'Revisando…' : 'Revisar ahora' }}
                    </button>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <div v-for="(label, key) in healthLabels" :key="key" class="flex items-start gap-2 p-3 rounded-xl border border-gray-100">
                        <span :class="['h-5 w-5 rounded-md flex items-center justify-center font-bold shrink-0', (healthStyle[health[key]?.status] || ['?', 'bg-gray-100 text-gray-500'])[1]]">
                            {{ (healthStyle[health[key]?.status] || ['?'])[0] }}
                        </span>
                        <div>
                            <p class="font-bold text-gray-900">{{ label }}</p>
                            <p class="text-gray-500">{{ health[key]?.message || 'Sin datos todavía.' }}</p>
                        </div>
                    </div>
                </div>
            </div>

            <form @submit.prevent="save" class="space-y-5">
                <div class="bg-white rounded-2xl border border-gray-100 shadow-2xs divide-y divide-gray-100">
                    <div v-for="rule in form.rules" :key="rule.type" class="p-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <label class="flex items-center gap-2 font-bold text-gray-900">
                                <input type="checkbox" v-model="rule.is_active" class="rounded h-4 w-4 text-blue-600" />
                                {{ rule.label }}
                            </label>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <button v-for="(label, key) in channels" :key="key" type="button" @click="toggle(rule.channels, key)" :disabled="!rule.is_active"
                                        :class="['px-2 py-1 rounded-lg font-bold border disabled:opacity-40', rule.channels.includes(key) ? 'bg-blue-600 border-blue-600 text-white' : 'border-gray-200 text-gray-600']">
                                    {{ label }}
                                </button>
                                <select v-model="rule.severity" :class="['border-gray-200 rounded-lg py-1 text-xs font-bold', severityStyle[rule.severity]]">
                                    <option v-for="s in severities" :key="s" :value="s">{{ s }}</option>
                                </select>
                            </div>
                        </div>
                        <div class="mt-2 flex flex-wrap items-center gap-1.5 text-gray-600">
                            <span>Reciben:</span>
                            <span class="px-2 py-0.5 rounded-md bg-gray-100 font-bold">Administrador</span>
                            <span v-for="r in rule.roles" :key="r" class="px-2 py-0.5 rounded-md bg-gray-100 font-bold">{{ r }}</span>
                            <span v-for="id in rule.user_ids" :key="id" class="px-2 py-0.5 rounded-md bg-violet-100 text-violet-800 font-bold">{{ userName(id) }}</span>
                            <button type="button" @click="expanded = expanded === rule.type ? null : rule.type" class="text-blue-600 font-bold">{{ expanded === rule.type ? 'Listo' : 'Cambiar' }}</button>
                        </div>
                        <div v-if="expanded === rule.type" class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3 p-3 rounded-xl bg-gray-50">
                            <div>
                                <p class="font-bold text-gray-700 mb-1">Roles</p>
                                <label v-for="r in roles" :key="r" class="flex items-center gap-2 py-0.5">
                                    <input type="checkbox" :checked="rule.roles.includes(r)" @change="toggle(rule.roles, r)" class="rounded h-4 w-4 text-blue-600" /> {{ r }}
                                </label>
                            </div>
                            <div>
                                <p class="font-bold text-gray-700 mb-1">Usuarios adicionales</p>
                                <div class="max-h-40 overflow-y-auto">
                                    <label v-for="u in users" :key="u.id" class="flex items-center gap-2 py-0.5">
                                        <input type="checkbox" :checked="rule.user_ids.includes(u.id)" @change="toggle(rule.user_ids, u.id)" class="rounded h-4 w-4 text-blue-600" /> {{ u.name }}
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs space-y-3">
                    <p class="font-bold text-gray-900">Canales externos</p>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">WhatsApp interno</label>
                            <input v-model="form.settings.whatsapp_number" :class="input" placeholder="51987654321" />
                            <p class="text-gray-500 mt-1">Solo llega si ese número escribió al negocio en las últimas 24 h (regla de Meta).</p>
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Correo</label>
                            <input v-model="form.settings.email" type="email" :class="input" placeholder="alertas@tuempresa.com" />
                            <p v-if="!mailConfigured" class="text-amber-700 mt-1">El correo no está configurado en el servidor (MAIL_MAILER).</p>
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Avisar si WhatsApp no envía eventos por (horas)</label>
                            <input v-model.number="form.settings.webhook_silence_hours" type="number" min="1" max="168" :class="input" />
                        </div>
                    </div>
                </div>

                <div v-if="Object.keys(form.errors).length" class="bg-red-50 text-red-700 rounded-xl p-3">
                    <p v-for="(e, f) in form.errors" :key="f">{{ e }}</p>
                </div>

                <div class="flex justify-end">
                    <button type="submit" :disabled="form.processing" class="bg-blue-600 hover:bg-blue-700 text-white font-bold px-5 py-2.5 rounded-xl disabled:opacity-50">Guardar reglas</button>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
