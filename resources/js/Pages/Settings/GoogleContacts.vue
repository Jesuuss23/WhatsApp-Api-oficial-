<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { CheckCircle2, ContactRound, Copy, ExternalLink, LogOut, RefreshCw } from 'lucide-vue-next';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiSwitch } from '@/Components/ui';
import { relative } from '@/lib/format';

/** Configuración → Google Contacts: una cuenta de Google de la empresa recibe los contactos de WhatsApp API. */
const props = defineProps({
    settings: { type: Object, required: true },
    stats: { type: Object, required: true },
});

const s = computed(() => props.settings);
const busy = ref(false);
const copied = ref(false);

const active = computed(() => s.value.connected && s.value.is_enabled);
const syncing = computed(() => active.value && s.value.initial_sync_started_at && !s.value.initial_sync_finished_at);
const percent = computed(() => (props.stats.eligible ? Math.round((props.stats.synced / props.stats.eligible) * 100) : 0));

const steps = computed(() => [
    { title: 'Conecta la cuenta', text: 'Usa una cuenta de Google de la empresa, no la personal.', done: s.value.connected },
    { title: 'Activa la sincronización', text: 'Se suben los contactos de la línea oficial.', done: active.value },
    { title: 'Edita en cualquier lado', text: 'Un nombre cambiado en el CRM o en Google se copia al otro.', done: active.value && !!s.value.initial_sync_finished_at },
]);

function toggle(value) {
    busy.value = true;
    router.put(route('settings.google-contacts.update'), { is_enabled: value }, { preserveScroll: true, onFinish: () => (busy.value = false) });
}

function syncNow() {
    busy.value = true;
    router.post(route('settings.google-contacts.sync'), {}, { preserveScroll: true, onFinish: () => (busy.value = false) });
}

function disconnect() {
    if (!confirm('¿Desconectar la cuenta de Google? Los contactos que ya están en Google se quedan allí.')) return;
    router.delete(route('settings.google-contacts.disconnect'), { preserveScroll: true });
}

async function copyRedirect() {
    await navigator.clipboard?.writeText(s.value.redirect_uri);
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
}
</script>

<template>
    <AuthenticatedLayout title="Google Contacts">
        <PageHeader title="Google Contacts" description="Guarda los contactos de WhatsApp API en el Google Contacts de la empresa, con el nombre que les pones en el CRM.">
            <UiBadge :tone="active ? 'success' : 'neutral'" dot>{{ active ? 'Sincronizando' : s.connected ? 'Pausada' : 'Sin conectar' }}</UiBadge>
        </PageHeader>

        <div class="mx-auto max-w-4xl space-y-4">
            <UiAlert v-if="!s.app_configured" tone="warning" title="Falta la app de Google">
                Configura <code>GOOGLE_CLIENT_ID</code> y <code>GOOGLE_CLIENT_SECRET</code> en el <code>.env</code> (son los mismos del ingreso con Google)
                y activa la <strong>People API</strong> en ese proyecto de Google Cloud.
            </UiAlert>

            <div class="rounded-2xl border border-line bg-gradient-to-br from-primary-soft/60 via-surface to-surface p-5 shadow-card">
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div class="flex items-center gap-3">
                        <span class="inline-flex h-11 w-11 items-center justify-center rounded-xl bg-primary text-primary-fg shadow-sm"><ContactRound class="h-5 w-5" /></span>
                        <div>
                            <p class="font-semibold text-fg">{{ s.account_email || 'Ninguna cuenta conectada' }}</p>
                            <p class="text-sm text-fg-muted">Los contactos quedan en el grupo «{{ s.group_name }}» de esa cuenta.</p>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <UiButton v-if="s.app_configured" :variant="s.connected ? 'soft' : 'primary'" :href="route('settings.google-contacts.connect')" :external="true">
                            {{ s.connected ? 'Volver a conectar' : 'Conectar cuenta de Google' }}
                        </UiButton>
                        <UiButton v-if="s.connected" variant="danger-soft" :icon="LogOut" @click="disconnect">Desconectar</UiButton>
                    </div>
                </div>
                <ol class="mt-5 grid gap-3 sm:grid-cols-3">
                    <li v-for="(step, i) in steps" :key="i" class="flex gap-3 rounded-xl border border-line/70 bg-surface/80 p-3">
                        <span :class="['inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold', step.done ? 'bg-success text-white' : 'bg-subtle text-fg-muted']">
                            <CheckCircle2 v-if="step.done" class="h-4 w-4" /><template v-else>{{ i + 1 }}</template>
                        </span>
                        <span class="min-w-0">
                            <span class="block text-sm font-medium text-fg">{{ step.title }}</span>
                            <span class="block text-xs text-fg-muted">{{ step.text }}</span>
                        </span>
                    </li>
                </ol>
            </div>

            <UiAlert v-if="s.last_error" tone="danger" title="Último error">
                {{ s.last_error }} <span v-if="s.last_error_at" class="text-fg-subtle">({{ relative(s.last_error_at) }})</span>
            </UiAlert>

            <div class="grid gap-4 md:grid-cols-5">
                <UiCard title="Sincronización" class="md:col-span-3">
                    <div class="space-y-4">
                        <UiSwitch :model-value="s.is_enabled" :disabled="!s.connected || busy" label="Sincronizar con Google Contacts"
                            description="Sube los contactos nuevos y los nombres editados, y trae los cambios hechos en Google cada 15 minutos." @update:model-value="toggle" />
                        <div>
                            <div class="mb-1 flex items-baseline justify-between text-sm">
                                <span class="text-fg-muted">Contactos en Google</span>
                                <span class="font-semibold tabular-nums text-fg">{{ stats.synced }} de {{ stats.eligible }}</span>
                            </div>
                            <div class="h-2 overflow-hidden rounded-full bg-subtle">
                                <div class="h-full rounded-full bg-primary transition-all" :style="{ width: percent + '%' }" />
                            </div>
                            <p v-if="syncing" class="mt-1 text-xs text-fg-subtle">Subiendo contactos de 200 en 200. Recarga la página para ver el avance.</p>
                            <p v-if="stats.failed" class="mt-1 text-xs text-warning">{{ stats.failed }} no se pudieron subir. «Sincronizar ahora» los vuelve a intentar.</p>
                        </div>
                        <dl class="grid grid-cols-2 gap-2 text-xs">
                            <div><dt class="text-fg-subtle">Último envío a Google</dt><dd class="text-fg">{{ s.last_push_at ? relative(s.last_push_at) : '—' }}</dd></div>
                            <div><dt class="text-fg-subtle">Últimos cambios traídos</dt><dd class="text-fg">{{ s.last_pull_at ? relative(s.last_pull_at) : '—' }}</dd></div>
                        </dl>
                        <UiButton :icon="RefreshCw" :disabled="!active" :loading="busy" @click="syncNow">Sincronizar ahora</UiButton>
                    </div>
                </UiCard>

                <UiCard title="Qué se sincroniza" class="md:col-span-2">
                    <ul class="space-y-2 text-sm text-fg-muted">
                        <li>• Nombre: el que pones en la ficha del cliente o, si no hay, el de WhatsApp.</li>
                        <li>• Celular en formato internacional.</li>
                        <li>• Solo clientes de la línea oficial (WhatsApp API). Los números personales de Evolution no se suben.</li>
                        <li>• Si renombras un contacto en Google, el cambio llega al CRM. Si lo borras en Google, se vuelve a crear la próxima vez que cambie su nombre en el CRM.</li>
                        <li>• Un cliente anonimizado se borra también de Google.</li>
                    </ul>
                </UiCard>
            </div>

            <UiCard title="Configurar la app de Google" description="Una sola vez, en el proyecto de Google Cloud del ingreso con Google.">
                <ol class="list-decimal space-y-1.5 pl-5 text-sm text-fg-muted">
                    <li>En <a href="https://console.cloud.google.com/apis/library/people.googleapis.com" target="_blank" rel="noopener" class="ui-link inline-flex items-center gap-1">Google Cloud → People API <ExternalLink class="h-3 w-3" /></a>, pulsa «Habilitar».</li>
                    <li>En «Credenciales», abre el cliente OAuth y agrega esta URI de redireccionamiento:
                        <button type="button" class="mt-1 flex items-center gap-1 rounded-lg bg-subtle px-2 py-1 font-mono text-xs text-fg" @click="copyRedirect">
                            {{ s.redirect_uri }} <Copy class="h-3 w-3" /> <span v-if="copied" class="font-sans text-success">Copiado</span>
                        </button>
                    </li>
                    <li>En «Pantalla de consentimiento», agrega el permiso de Contactos. Si la app está en modo de prueba, agrega la cuenta como usuario de prueba.</li>
                </ol>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
