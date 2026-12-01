<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Activity, AlertTriangle, BellRing, CheckCircle2, HelpCircle, XCircle } from 'lucide-vue-next';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiField, UiInput, UiSelect, UiSwitch } from '@/Components/ui';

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
    ok: [CheckCircle2, 'text-success'],
    warn: [AlertTriangle, 'text-warning'],
    fail: [XCircle, 'text-danger'],
};
const healthOf = (key) => healthStyle[props.health[key]?.status] || [HelpCircle, 'text-fg-subtle'];
const severityOptions = () => props.severities.map((s) => ({ value: s, label: s.charAt(0).toUpperCase() + s.slice(1) }));
const userName = (id) => props.users.find((u) => u.id === id)?.name ?? `#${id}`;
</script>

<template>
    <AuthenticatedLayout title="Reglas de alertas">
        <PageHeader title="Reglas de alertas" description="Quién recibe cada aviso y por qué canal. El Administrador recibe todas.">
            <UiButton :icon="BellRing" :loading="testing" @click="test">Enviarme una prueba</UiButton>
        </PageHeader>

        <div class="mx-auto max-w-5xl space-y-4">
            <UiCard title="Estado del sistema" :description="`Se revisa solo cada 5 minutos. Última revisión: ${lastHealthAt || 'todavía no'}.`">
                <template #actions>
                    <UiButton size="sm" :icon="Activity" :loading="checking" @click="runHealth">Revisar ahora</UiButton>
                </template>
                <div class="grid gap-2 sm:grid-cols-2">
                    <div v-for="(label, key) in healthLabels" :key="key" class="flex items-start gap-3 rounded-lg border border-line p-3">
                        <component :is="healthOf(key)[0]" :class="['mt-0.5 h-4 w-4 shrink-0', healthOf(key)[1]]" />
                        <div class="min-w-0 text-sm">
                            <p class="font-medium text-fg">{{ label }}</p>
                            <p class="text-xs text-fg-subtle">{{ health[key]?.message || 'Sin datos todavía.' }}</p>
                        </div>
                    </div>
                </div>
            </UiCard>

            <form class="space-y-4" @submit.prevent="save">
                <UiCard title="Avisos" flush>
                    <ul class="divide-y divide-line">
                        <li v-for="rule in form.rules" :key="rule.type" class="px-5 py-4">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <UiSwitch v-model="rule.is_active" :label="rule.label" />
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <button
                                        v-for="(label, key) in channels"
                                        :key="key"
                                        type="button"
                                        :disabled="!rule.is_active"
                                        :aria-pressed="rule.channels.includes(key)"
                                        :class="['rounded-md border px-2 py-1 text-xs font-medium disabled:opacity-40', rule.channels.includes(key) ? 'border-primary bg-primary text-primary-fg' : 'border-line text-fg-muted hover:bg-subtle']"
                                        @click="toggle(rule.channels, key)"
                                    >{{ label }}</button>
                                    <UiSelect v-model="rule.severity" size="sm" class="w-auto" :options="severityOptions()" aria-label="Severidad" />
                                </div>
                            </div>
                            <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs text-fg-muted">
                                <span>Reciben:</span>
                                <UiBadge size="xs">Administrador</UiBadge>
                                <UiBadge v-for="r in rule.roles" :key="r" size="xs">{{ r }}</UiBadge>
                                <UiBadge v-for="id in rule.user_ids" :key="id" tone="accent" size="xs">{{ userName(id) }}</UiBadge>
                                <button type="button" class="ui-link" @click="expanded = expanded === rule.type ? null : rule.type">{{ expanded === rule.type ? 'Listo' : 'Cambiar' }}</button>
                            </div>
                            <div v-if="expanded === rule.type" class="mt-3 grid gap-4 rounded-lg bg-subtle p-3 sm:grid-cols-2">
                                <div class="space-y-1.5">
                                    <p class="ui-label">Roles</p>
                                    <UiCheckbox v-for="r in roles" :key="r" v-model="rule.roles" :value="r" :label="r" class="flex" />
                                </div>
                                <div class="space-y-1.5">
                                    <p class="ui-label">Usuarios adicionales</p>
                                    <div class="max-h-40 space-y-1.5 overflow-y-auto">
                                        <UiCheckbox v-for="u in users" :key="u.id" v-model="rule.user_ids" :value="u.id" :label="u.name" class="flex" />
                                    </div>
                                </div>
                            </div>
                        </li>
                    </ul>
                </UiCard>

                <UiCard title="Canales externos">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <UiField label="WhatsApp interno" hint="Solo llega si ese número escribió al negocio en las últimas 24 h (regla de Meta).">
                            <UiInput v-model="form.settings.whatsapp_number" placeholder="51987654321" />
                        </UiField>
                        <UiField label="Correo" :hint="mailConfigured ? null : 'El correo no está configurado en el servidor (MAIL_MAILER).'">
                            <UiInput v-model="form.settings.email" type="email" placeholder="alertas@tuempresa.com" />
                        </UiField>
                        <UiField label="Avisar si WhatsApp no envía eventos por (horas)">
                            <UiInput v-model.number="form.settings.webhook_silence_hours" type="number" min="1" max="168" />
                        </UiField>
                    </div>
                    <template #footer>
                        <UiButton type="submit" variant="primary" :loading="form.processing">Guardar reglas</UiButton>
                    </template>
                </UiCard>

                <UiAlert v-if="Object.keys(form.errors).length" tone="danger">
                    <p v-for="(e, f) in form.errors" :key="f">{{ e }}</p>
                </UiAlert>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
