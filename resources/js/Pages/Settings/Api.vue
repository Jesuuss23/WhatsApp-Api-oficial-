<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { BookOpen, Copy, KeyRound, Pencil, Plus, RefreshCw, Send, Trash2, Webhook } from 'lucide-vue-next';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiField, UiInput, UiModal, UiSwitch } from '@/Components/ui';

const props = defineProps({
    clients: Array,
    endpoints: Array,
    deliveries: Array,
    abilities: Object,
    events: Object,
    baseUrl: String,
});

const page = usePage();
const secret = computed(() => page.props.flash?.secret);
const copied = ref(false);
function copySecret() {
    navigator.clipboard?.writeText(secret.value.value);
    copied.value = true;
}

const fmt = (v) => (v ? new Date(v).toLocaleString('es-PE', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—');
const done = { preserveScroll: true };

// ----- Integraciones
const clientOpen = ref(false);
const client = useForm({ name: '', description: '', abilities: [], expires_in_days: '' });
function openClient() {
    client.reset();
    client.clearErrors();
    clientOpen.value = true;
}
const saveClient = () => client.post(route('settings.api.clients.store'), { ...done, onSuccess: () => (clientOpen.value = false) });
function rotate(c) {
    if (confirm(`El token actual de «${c.name}» dejará de funcionar. ¿Crear uno nuevo?`)) router.post(route('settings.api.clients.token', c.id), {}, done);
}
const toggle = (c) => router.put(route('settings.api.clients.toggle', c.id), {}, done);
function removeClient(c) {
    if (confirm(`¿Eliminar la integración «${c.name}»? Su token deja de funcionar.`)) router.delete(route('settings.api.clients.destroy', c.id), done);
}

// ----- Webhooks
const editing = ref(null);
const hook = useForm({ name: '', url: '', events: [], is_active: true });
function openHook(e = null) {
    hook.clearErrors();
    hook.defaults({ name: e?.name ?? '', url: e?.url ?? '', events: e?.events ?? ['message.received'], is_active: e?.is_active ?? true });
    hook.reset();
    editing.value = e ?? {};
}
function saveHook() {
    const opts = { ...done, onSuccess: () => (editing.value = null) };
    editing.value?.id ? hook.put(route('settings.api.webhooks.update', editing.value.id), opts) : hook.post(route('settings.api.webhooks.store'), opts);
}
const testing = ref(null);
function test(e) {
    testing.value = e.id;
    router.post(route('settings.api.webhooks.test', e.id), {}, { ...done, onFinish: () => (testing.value = null) });
}
function rotateSecret(e) {
    if (confirm(`El secreto actual de «${e.name}» deja de servir para verificar firmas. ¿Cambiarlo?`)) router.post(route('settings.api.webhooks.secret', e.id), {}, done);
}
function removeHook(e) {
    if (confirm(`¿Eliminar el webhook «${e.name}»?`)) router.delete(route('settings.api.webhooks.destroy', e.id), done);
}
const retry = (d) => router.post(route('settings.api.deliveries.retry', d.id), {}, done);
const tone = { sent: 'success', pending: 'warning', failed: 'danger' };
const label = { sent: 'Entregado', pending: 'Reintentando', failed: 'Falló' };
</script>

<template>
    <AuthenticatedLayout title="API e integraciones">
        <PageHeader title="API e integraciones" description="Conecta otros sistemas: tokens para usar la API y avisos (webhooks) firmados cuando pasa algo en el panel.">
            <UiButton :href="route('settings.api.docs')" :icon="BookOpen" size="sm">Documentación</UiButton>
        </PageHeader>

        <UiAlert v-if="secret" tone="warning" :title="secret.title" class="mb-6">
            <p class="mb-2">Cópialo ahora y guárdalo en el otro sistema. Por seguridad no se volverá a mostrar.</p>
            <code class="block break-all rounded-lg bg-surface px-3 py-2 font-mono text-sm text-fg">{{ secret.value }}</code>
            <UiButton size="xs" class="mt-3" :icon="Copy" @click="copySecret">{{ copied ? 'Copiado' : 'Copiar' }}</UiButton>
        </UiAlert>

        <div class="space-y-6">
            <UiCard title="Integraciones (tokens de la API)" :description="`Cada sistema externo usa su propio token con los permisos que elijas. Dirección base: ${baseUrl}`">
                <template #actions>
                    <UiButton size="sm" variant="primary" :icon="Plus" @click="openClient">Nueva integración</UiButton>
                </template>
                <ul v-if="clients.length" class="divide-y divide-line">
                    <li v-for="c in clients" :key="c.id" class="flex flex-wrap items-start gap-3 py-3 first:pt-0 last:pb-0">
                        <KeyRound class="mt-0.5 h-4 w-4 text-fg-subtle" />
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-2 text-sm font-medium text-fg">
                                {{ c.name }}
                                <UiBadge v-if="!c.is_active" tone="neutral">Desactivada</UiBadge>
                                <UiBadge v-else-if="c.token?.expired" tone="danger">Token vencido</UiBadge>
                            </p>
                            <p v-if="c.description" class="text-xs text-fg-muted">{{ c.description }}</p>
                            <div class="mt-1 flex flex-wrap gap-1">
                                <UiBadge v-for="a in c.abilities" :key="a" tone="info">{{ abilities[a] ?? a }}</UiBadge>
                            </div>
                            <p class="mt-1 text-xs text-fg-subtle">
                                Último uso {{ fmt(c.last_used_at) }}
                                <template v-if="c.token"> · Token creado {{ fmt(c.token.created_at) }} · {{ c.token.expires_at ? `vence ${fmt(c.token.expires_at)}` : 'sin vencimiento' }}</template>
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <UiSwitch :model-value="c.is_active" :aria-label="`Activar ${c.name}`" @update:model-value="toggle(c)" />
                            <UiButton size="xs" :icon="RefreshCw" @click="rotate(c)">Token nuevo</UiButton>
                            <UiButton size="xs" variant="danger-soft" :icon="Trash2" @click="removeClient(c)">Eliminar</UiButton>
                        </div>
                    </li>
                </ul>
                <p v-else class="text-sm text-fg-muted">Aún no hay integraciones.</p>
            </UiCard>

            <UiCard title="Webhooks" description="Enviamos un POST firmado a tu URL cuando ocurre el evento. Si no responde, se reintenta hasta por 5 horas.">
                <template #actions>
                    <UiButton size="sm" variant="primary" :icon="Plus" @click="openHook()">Nuevo webhook</UiButton>
                </template>
                <ul v-if="endpoints.length" class="divide-y divide-line">
                    <li v-for="e in endpoints" :key="e.id" class="flex flex-wrap items-start gap-3 py-3 first:pt-0 last:pb-0">
                        <Webhook class="mt-0.5 h-4 w-4 text-fg-subtle" />
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-2 text-sm font-medium text-fg">
                                {{ e.name }}
                                <UiBadge v-if="!e.is_active" tone="neutral">Apagado</UiBadge>
                                <UiBadge v-else-if="e.consecutive_failures" tone="danger">{{ e.consecutive_failures }} fallo(s) seguidos</UiBadge>
                            </p>
                            <p class="break-all font-mono text-xs text-fg-muted">{{ e.url }}</p>
                            <div class="mt-1 flex flex-wrap gap-1">
                                <UiBadge v-for="ev in e.events" :key="ev" tone="info">{{ ev }}</UiBadge>
                            </div>
                            <p class="mt-1 text-xs text-fg-subtle">Último éxito {{ fmt(e.last_success_at) }}<template v-if="e.last_error"> · Último error: {{ e.last_error }}</template></p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <UiButton size="xs" :icon="Send" :loading="testing === e.id" @click="test(e)">Probar</UiButton>
                            <UiButton size="xs" :icon="Pencil" @click="openHook(e)">Editar</UiButton>
                            <UiButton size="xs" :icon="KeyRound" @click="rotateSecret(e)">Secreto nuevo</UiButton>
                            <UiButton size="xs" variant="danger-soft" :icon="Trash2" @click="removeHook(e)">Eliminar</UiButton>
                        </div>
                    </li>
                </ul>
                <p v-else class="text-sm text-fg-muted">Aún no hay webhooks.</p>
            </UiCard>

            <UiCard v-if="deliveries.length" title="Últimos envíos de webhooks">
                <ul class="divide-y divide-line">
                    <li v-for="d in deliveries" :key="d.id" class="flex flex-wrap items-center gap-3 py-2 text-sm first:pt-0 last:pb-0">
                        <UiBadge :tone="tone[d.status]">{{ label[d.status] ?? d.status }}</UiBadge>
                        <span class="font-mono text-xs text-fg">{{ d.event }}</span>
                        <span class="text-xs text-fg-muted">→ {{ d.endpoint ?? 'eliminado' }}</span>
                        <span class="min-w-0 flex-1 truncate text-xs text-fg-subtle">
                            {{ fmt(d.created_at) }} · {{ d.attempts }} intento(s)<template v-if="d.last_error"> · {{ d.last_error }}</template>
                            <template v-if="d.status === 'pending' && d.next_attempt_at"> · próximo {{ fmt(d.next_attempt_at) }}</template>
                        </span>
                        <UiButton v-if="d.status !== 'sent' && d.endpoint" size="xs" :icon="RefreshCw" @click="retry(d)">Reenviar</UiButton>
                    </li>
                </ul>
            </UiCard>
        </div>

        <UiModal :show="clientOpen" title="Nueva integración" size="md" @close="clientOpen = false">
            <form id="client-form" class="space-y-4" @submit.prevent="saveClient">
                <UiField label="Nombre" :error="client.errors.name" required><UiInput v-model="client.name" placeholder="Sistema de facturación" /></UiField>
                <UiField label="Descripción" :error="client.errors.description"><UiInput v-model="client.description" placeholder="Para qué se usa (opcional)" /></UiField>
                <UiField label="Permisos" :error="client.errors.abilities" required>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <UiCheckbox v-for="(text, key) in abilities" :key="key" v-model="client.abilities" :value="key" :label="text" :description="key" />
                    </div>
                </UiField>
                <UiField label="Vence en (días)" :error="client.errors.expires_in_days" hint="Vacío = no vence. Recomendado: 365.">
                    <UiInput v-model="client.expires_in_days" type="number" min="1" max="730" class="w-32" />
                </UiField>
            </form>
            <template #footer>
                <UiButton @click="clientOpen = false">Cancelar</UiButton>
                <UiButton type="submit" form="client-form" variant="primary" :loading="client.processing">Crear y ver token</UiButton>
            </template>
        </UiModal>

        <UiModal :show="editing !== null" :title="editing?.id ? 'Editar webhook' : 'Nuevo webhook'" size="md" @close="editing = null">
            <form id="hook-form" class="space-y-4" @submit.prevent="saveHook">
                <UiField label="Nombre" :error="hook.errors.name" required><UiInput v-model="hook.name" placeholder="CRM de ventas" /></UiField>
                <UiField label="URL que recibe los avisos" :error="hook.errors.url" required><UiInput v-model="hook.url" type="url" placeholder="https://mi-sistema.pe/webhooks/crm" /></UiField>
                <UiField label="Eventos" :error="hook.errors.events" required>
                    <div class="grid gap-2">
                        <UiCheckbox v-for="(text, key) in events" :key="key" v-model="hook.events" :value="key" :label="text" :description="key" />
                    </div>
                </UiField>
                <UiSwitch v-if="editing?.id" v-model="hook.is_active" label="Activo" />
            </form>
            <template #footer>
                <UiButton @click="editing = null">Cancelar</UiButton>
                <UiButton type="submit" form="hook-form" variant="primary" :loading="hook.processing">Guardar</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
