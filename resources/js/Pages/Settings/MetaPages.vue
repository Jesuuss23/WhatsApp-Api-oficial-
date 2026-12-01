<script setup>
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Copy, Instagram, MessageCircle, Pencil, PlugZap, Plus, Trash2 } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiField, UiInput, UiModal, UiSwitch } from '@/Components/ui';

const props = defineProps({
    pages: Array,
    webhookUrl: String,
    verifyToken: String,
    hasAppSecret: Boolean,
    contacts: Object,
});

const copied = ref('');
async function copy(value, key) {
    try {
        await navigator.clipboard.writeText(value);
        copied.value = key;
        setTimeout(() => (copied.value = ''), 1500);
    } catch {
        /* sin permiso de portapapeles */
    }
}

const editing = ref(null); // {} = nueva
const form = useForm({ name: '', page_id: '', access_token: '', messenger_enabled: true, instagram_enabled: true, is_active: true });
function open(page = null) {
    editing.value = page ?? {};
    form.defaults({
        name: page?.name ?? '',
        page_id: page?.page_id ?? '',
        access_token: '',
        messenger_enabled: page?.messenger_enabled ?? true,
        instagram_enabled: page?.instagram_enabled ?? true,
        is_active: page?.is_active ?? true,
    });
    form.reset();
    form.clearErrors();
}
function save() {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    editing.value?.id ? form.put(route('settings.meta.update', editing.value.id), opts) : form.post(route('settings.meta.store'), opts);
}
const testing = ref(null);
function test(page) {
    testing.value = page.id;
    router.post(route('settings.meta.test', page.id), {}, { preserveScroll: true, onFinish: () => (testing.value = null) });
}
function remove(page) {
    if (!confirm(`¿Desconectar «${page.name}»? Sus chats quedan en la bandeja pero ya no se podrán responder.`)) return;
    router.delete(route('settings.meta.destroy', page.id), { preserveScroll: true });
}
</script>

<template>
    <AuthenticatedLayout title="Facebook e Instagram">
        <PageHeader title="Facebook e Instagram" description="Atiende los mensajes de Messenger y de Instagram en la misma bandeja que WhatsApp, con la IA, los flujos y el reparto de chats.">
            <UiButton variant="primary" :icon="Plus" @click="open()">Conectar página</UiButton>
        </PageHeader>

        <div class="mx-auto max-w-5xl space-y-4">
            <UiAlert v-if="!hasAppSecret" tone="warning">Primero guarda el App Secret en Conexión WhatsApp: con él se comprueba que cada mensaje viene de Meta.</UiAlert>

            <UiCard v-if="!pages.length" title="Aún no hay páginas conectadas">
                <ol class="list-decimal space-y-1.5 pl-5 text-sm text-fg-muted">
                    <li>En Meta for Developers, agrega a tu app los productos <strong>Messenger</strong> e <strong>Instagram</strong>.</li>
                    <li>Genera un <strong>token de página</strong> con los permisos pages_messaging, pages_manage_metadata e instagram_manage_messages.</li>
                    <li>Pulsa «Conectar página», pega el ID de la página y el token. Si la página tiene Instagram profesional vinculado, lo detectamos solos.</li>
                    <li>Configura el webhook de abajo y suscribe la página a los campos <code>messages</code> y <code>messaging_postbacks</code>.</li>
                </ol>
            </UiCard>

            <UiCard v-for="p in pages" :key="p.id">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="flex flex-wrap items-center gap-2 font-semibold text-fg">
                            {{ p.name }}
                            <UiBadge v-if="!p.is_active">Pausada</UiBadge>
                            <UiBadge v-else-if="p.last_error" tone="danger" dot>Error</UiBadge>
                            <UiBadge v-else-if="p.last_verified_at" tone="success" dot>Conectada</UiBadge>
                            <UiBadge v-else tone="warning" dot>Sin probar</UiBadge>
                        </p>
                        <p class="mt-0.5 text-xs text-fg-subtle">Página {{ p.page_id }} · token {{ p.access_token_masked }} · {{ p.open_chats }} chats abiertos · último mensaje {{ p.last_webhook_at ?? 'nunca' }}</p>
                        <p v-if="p.last_error" class="mt-1 text-xs text-danger">{{ p.last_error }}</p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <UiBadge :tone="p.messenger_enabled ? 'info' : 'neutral'" :icon="MessageCircle">Messenger {{ p.messenger_enabled ? 'activo' : 'apagado' }}</UiBadge>
                            <UiBadge v-if="p.instagram_account_id" :tone="p.instagram_enabled ? 'accent' : 'neutral'" :icon="Instagram">
                                Instagram {{ p.instagram_username ? '@' + p.instagram_username : '' }} {{ p.instagram_enabled ? 'activo' : 'apagado' }}
                            </UiBadge>
                            <UiBadge v-else :icon="Instagram">Sin Instagram vinculado</UiBadge>
                        </div>
                    </div>
                    <div class="flex gap-1">
                        <UiButton size="sm" variant="ghost" :icon="PlugZap" :loading="testing === p.id" @click="test(p)">Probar</UiButton>
                        <UiButton size="sm" variant="ghost" :icon="Pencil" @click="open(p)">Editar</UiButton>
                        <UiButton size="sm" variant="ghost" :icon="Trash2" icon-only :aria-label="`Desconectar ${p.name}`" @click="remove(p)" />
                    </div>
                </div>
            </UiCard>

            <UiCard title="Webhook para Messenger e Instagram" description="Meta for Developers → tu app → Messenger (y Instagram) → Configuración → Webhooks. Usa el mismo App Secret que WhatsApp.">
                <div class="grid gap-4 md:grid-cols-2">
                    <UiField label="URL de devolución de llamada">
                        <div class="flex gap-2">
                            <UiInput :model-value="webhookUrl" readonly class="min-w-0 flex-1 font-mono" />
                            <UiButton :icon="Copy" @click="copy(webhookUrl, 'url')">{{ copied === 'url' ? 'Copiado' : 'Copiar' }}</UiButton>
                        </div>
                    </UiField>
                    <UiField label="Token de verificación">
                        <div class="flex gap-2">
                            <UiInput :model-value="verifyToken || 'Guárdalo primero en Conexión WhatsApp'" readonly class="min-w-0 flex-1 font-mono" />
                            <UiButton :icon="Copy" :disabled="!verifyToken" @click="copy(verifyToken, 'token')">{{ copied === 'token' ? 'Copiado' : 'Copiar' }}</UiButton>
                        </div>
                    </UiField>
                </div>
                <p class="mt-3 text-xs text-fg-subtle">
                    Messenger e Instagram solo permiten responder dentro de las 24 horas desde el último mensaje del cliente y no tienen plantillas. Las campañas y los avisos de pedidos siguen saliendo solo por WhatsApp.
                    Clientes atendidos hasta hoy: {{ contacts.messenger }} por Messenger y {{ contacts.instagram }} por Instagram.
                </p>
            </UiCard>
        </div>

        <UiModal :show="!!editing" :title="editing?.id ? `Editar ${editing.name}` : 'Conectar página de Facebook'" size="md" @close="editing = null">
            <form id="meta-form" class="space-y-4" @submit.prevent="save">
                <UiField label="ID de la página" hint="En tu página: Información → Transparencia de la página, o en Meta Business Suite." :error="form.errors.page_id" for="meta-page">
                    <UiInput id="meta-page" v-model="form.page_id" inputmode="numeric" class="font-mono" />
                </UiField>
                <UiField label="Token de acceso de la página" hint="Mejor uno permanente, creado con un usuario del sistema." :error="form.errors.access_token" for="meta-token">
                    <UiInput id="meta-token" v-model="form.access_token" type="password" autocomplete="new-password" class="font-mono"
                        :placeholder="editing?.access_token_masked ? `Guardado ${editing.access_token_masked} · vacío para conservarlo` : 'EAAG…'" />
                </UiField>
                <UiField label="Nombre (opcional)" hint="Si lo dejas vacío, usamos el nombre de la página en Facebook." :error="form.errors.name" for="meta-name">
                    <UiInput id="meta-name" v-model="form.name" maxlength="100" />
                </UiField>
                <UiSwitch v-model="form.messenger_enabled" label="Atender Messenger" />
                <UiSwitch v-model="form.instagram_enabled" label="Atender Instagram" description="Si la página tiene una cuenta de Instagram profesional vinculada." />
                <UiSwitch v-if="editing?.id" v-model="form.is_active" label="Página activa" />
            </form>
            <template #footer>
                <UiButton @click="editing = null">Cancelar</UiButton>
                <UiButton type="submit" form="meta-form" variant="primary" :loading="form.processing">{{ editing?.id ? 'Guardar' : 'Conectar y probar' }}</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
