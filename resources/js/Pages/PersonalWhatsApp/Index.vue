<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import axios from 'axios';
import { router, useForm } from '@inertiajs/vue3';
import { CheckCircle2, LogOut, Plus, QrCode, RefreshCw, Send, Server, Settings2, ShieldAlert, Trash2, Users } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiEmpty, UiField, UiInput, UiModal } from '@/Components/ui';

const props = defineProps({
    accounts: Array,
    server: Object,
    serverReady: Boolean,
    team: Array,
    justCreated: Number,
});

const tone = { connected: 'success', connecting: 'info', pending_qr: 'warning', disconnected: 'neutral', blocked: 'danger' };

// Servidor Evolution (solo administrador)
const serverForm = useForm({ base_url: props.server?.base_url ?? '', api_key: '' });
const saveServer = () => serverForm.put(route('personal-whatsapp.server'), { preserveScroll: true, onSuccess: () => serverForm.reset('api_key') });

// Aviso antes de cualquier QR (número nuevo o volver a vincular)
const warning = ref(null); // { account?: {...} }
const linkForm = useForm({ name: '', accepted_risk: false });
function startLink(account = null) {
    linkForm.reset();
    linkForm.clearErrors();
    warning.value = { account };
}
function confirmLink() {
    const account = warning.value?.account;
    if (account) {
        warning.value = null;
        openQr(account);
        return;
    }
    linkForm.post(route('personal-whatsapp.store'), { preserveScroll: true, onSuccess: () => (warning.value = null) });
}
const canContinue = computed(() => linkForm.accepted_risk && (warning.value?.account || linkForm.name.trim()));

// QR en vivo
const qrFor = ref(null);
const qr = ref({ status: null, qr: null, pairing_code: null, error: null });
let poll = null;
function stopPoll() {
    clearTimeout(poll);
    poll = null;
}
async function fetchQr() {
    if (!qrFor.value) return;
    try {
        const { data } = await axios.get(route('personal-whatsapp.qr', qrFor.value.id));
        qr.value = data;
        if (data.status === 'connected') {
            stopPoll();
            router.reload({ only: ['accounts'] });
            return;
        }
    } catch {
        qr.value = { ...qr.value, error: 'No se pudo consultar el QR. Reintentando…' };
    }
    poll = setTimeout(fetchQr, 4000);
}
function openQr(account) {
    qrFor.value = account;
    qr.value = { status: account.status, qr: null, pairing_code: null, error: null };
    stopPoll();
    fetchQr();
}
function closeQr() {
    stopPoll();
    qrFor.value = null;
    router.reload({ only: ['accounts'] });
}
onBeforeUnmount(stopPoll);
watch(
    () => props.justCreated,
    (id) => {
        const account = id && props.accounts.find((a) => a.id === id);
        if (account) openQr(account);
    },
    { immediate: true },
);

// Ajustes de un número
const editing = ref(null);
const editForm = useForm({ name: '', min_delay_seconds: 4, max_delay_seconds: 12, daily_limit: 150, user_ids: [] });
function openEdit(a) {
    editing.value = a;
    editForm.defaults({ name: a.name, min_delay_seconds: a.min_delay_seconds, max_delay_seconds: a.max_delay_seconds, daily_limit: a.daily_limit, user_ids: [...a.user_ids] });
    editForm.reset();
    editForm.clearErrors();
}
function toggleUser(id) {
    const i = editForm.user_ids.indexOf(id);
    i === -1 ? editForm.user_ids.push(id) : editForm.user_ids.splice(i, 1);
}
const saveEdit = () => editForm.put(route('personal-whatsapp.update', editing.value.id), { preserveScroll: true, onSuccess: () => (editing.value = null) });

const busy = ref('');
function act(key, method, url) {
    busy.value = key;
    router[method](url, {}, { preserveScroll: true, onFinish: () => (busy.value = '') });
}
// Mensaje de prueba (sale por la cola con pausa y «escribiendo…»)
const testing = ref(null);
const testForm = useForm({ to: '', text: 'Hola, es una prueba desde el panel.' });
function openTest(a) {
    testing.value = a;
    testForm.clearErrors();
}
const sendTest = () => testForm.post(route('personal-whatsapp.test', testing.value.id), { preserveScroll: true, onSuccess: () => (testing.value = null) });
const statusLabel = { queued: 'En cola', sending: 'Enviando', sent: 'Enviado', delivered: 'Entregado', read: 'Leído', failed: 'Falló' };
const statusTone = { queued: 'neutral', sending: 'info', sent: 'info', delivered: 'success', read: 'success', failed: 'danger' };

function logout(a) {
    if (confirm(`¿Desconectar «${a.name}»? El teléfono deja de estar vinculado al panel.`)) act(`out-${a.id}`, 'post', route('personal-whatsapp.logout', a.id));
}
function remove(a) {
    if (confirm(`¿Quitar «${a.name}»? Se cierra la sesión y se borra la instancia en el servidor Evolution.`)) act(`del-${a.id}`, 'delete', route('personal-whatsapp.destroy', a.id));
}
</script>

<template>
    <AuthenticatedLayout title="WhatsApp personal">
        <PageHeader title="WhatsApp personal (QR)" description="Números personales vinculados como WhatsApp Web, para uso interno del equipo. Van aparte de la API oficial y no atienden clientes.">
            <UiButton variant="primary" :icon="Plus" :disabled="!serverReady" @click="startLink()">Vincular número</UiButton>
        </PageHeader>

        <div class="mx-auto max-w-5xl space-y-4">
            <UiAlert v-if="!serverReady" tone="warning">
                Falta conectar el servidor de Evolution API.{{ server ? ' Complétalo abajo.' : ' Pídeselo al administrador.' }}
            </UiAlert>

            <UiCard v-if="!accounts.length" :padded="false">
                <UiEmpty :icon="QrCode" title="Aún no hay números personales" description="Pulsa «Vincular número» y escanea el QR desde WhatsApp → Dispositivos vinculados." />
            </UiCard>

            <UiCard v-for="a in accounts" :key="a.id">
                <div v-if="a.restricted" class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="flex flex-wrap items-center gap-2 font-semibold text-fg">
                            {{ a.name }}
                            <UiBadge :tone="tone[a.status] ?? 'neutral'" dot>{{ a.status_label }}</UiBadge>
                            <UiBadge tone="neutral">Privado</UiBadge>
                        </p>
                        <p class="mt-0.5 text-xs text-fg-subtle">
                            <template v-if="a.phone">+{{ a.phone }} · </template>Dueño: {{ a.owner ?? '—' }}<template v-if="a.users.length"> · También lo usan: {{ a.users.join(', ') }}</template>
                        </p>
                        <p class="mt-0.5 text-xs text-fg-subtle">Solo su dueño y quienes él autorice en «Ajustes» ven sus chats y escriben con él.</p>
                    </div>
                    <div v-if="a.can_remove" class="flex flex-wrap gap-1">
                        <UiButton v-if="a.status === 'connected'" size="sm" variant="ghost" :icon="LogOut" :loading="busy === `out-${a.id}`" @click="logout(a)">Desconectar</UiButton>
                        <UiButton size="sm" variant="ghost" :icon="Trash2" icon-only :aria-label="`Quitar ${a.name}`" :loading="busy === `del-${a.id}`" @click="remove(a)" />
                    </div>
                </div>
                <template v-else>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="flex flex-wrap items-center gap-2 font-semibold text-fg">
                            {{ a.name }}
                            <UiBadge :tone="tone[a.status] ?? 'neutral'" dot>{{ a.status_label }}</UiBadge>
                        </p>
                        <p class="mt-0.5 text-xs text-fg-subtle">
                            <template v-if="a.phone">+{{ a.phone }}<template v-if="a.profile_name"> ({{ a.profile_name }})</template> · </template>
                            Dueño: {{ a.owner ?? '—' }}<template v-if="a.users.length"> · También lo usan: {{ a.users.join(', ') }}</template>
                        </p>
                        <p class="mt-0.5 text-xs text-fg-subtle">
                            Espera entre envíos: {{ a.min_delay_seconds }} a {{ a.max_delay_seconds }} s · hasta {{ a.daily_limit }} envíos al día
                            <template v-if="a.last_connected_at"> · conectado {{ a.last_connected_at }}</template>
                        </p>
                        <p class="mt-0.5 text-xs text-fg-subtle">
                            {{ a.chats_count }} chats y grupos · hoy {{ a.sent_today }} enviados<template v-if="a.queued_count">, {{ a.queued_count }} en cola</template><template v-if="a.failed_today">, <span class="text-danger">{{ a.failed_today }} fallidos</span></template>
                        </p>
                        <p v-if="a.status === 'connected'" class="mt-0.5 text-xs text-fg-subtle">
                            Último aviso de Evolution: {{ a.last_webhook_at || 'ninguno' }}
                            · historial en la bandeja: {{ a.history_imported_at ? `traído ${a.history_imported_at}` : 'pendiente' }}
                        </p>
                        <p v-if="a.disconnect_reason && a.status !== 'connected'" class="mt-1 text-xs text-danger">{{ a.disconnect_reason }}</p>
                        <p v-else-if="a.last_error" class="mt-1 text-xs text-danger">{{ a.last_error }}</p>
                    </div>
                    <div class="flex flex-wrap gap-1">
                        <UiButton v-if="a.can_manage && a.status !== 'connected'" size="sm" :icon="QrCode" @click="startLink(a)">Vincular con QR</UiButton>
                        <template v-if="a.status === 'connected'">
                            <UiButton size="sm" variant="ghost" :icon="Users" :loading="busy === `sync-${a.id}`" @click="act(`sync-${a.id}`, 'post', route('personal-whatsapp.chats.sync', a.id))">Sincronizar y traer chats</UiButton>
                            <UiButton size="sm" variant="ghost" :icon="Send" @click="openTest(a)">Prueba</UiButton>
                        </template>
                        <UiButton size="sm" variant="ghost" :icon="RefreshCw" :loading="busy === `ref-${a.id}`" @click="act(`ref-${a.id}`, 'post', route('personal-whatsapp.refresh', a.id))">Comprobar</UiButton>
                        <template v-if="a.can_manage">
                            <UiButton size="sm" variant="ghost" :icon="Settings2" @click="openEdit(a)">Ajustes</UiButton>
                        </template>
                        <template v-if="a.can_remove">
                            <UiButton v-if="a.status === 'connected'" size="sm" variant="ghost" :icon="LogOut" :loading="busy === `out-${a.id}`" @click="logout(a)">Desconectar</UiButton>
                            <UiButton size="sm" variant="ghost" :icon="Trash2" icon-only :aria-label="`Quitar ${a.name}`" :loading="busy === `del-${a.id}`" @click="remove(a)" />
                        </template>
                    </div>
                </div>
                <ul v-if="a.recent.length" class="mt-3 divide-y divide-line rounded-lg border border-line text-sm">
                    <li v-for="m in a.recent" :key="m.id" class="flex items-center gap-3 px-3 py-1.5">
                        <span class="w-20 shrink-0 text-xs text-fg-subtle">{{ m.at }}</span>
                        <span class="min-w-0 flex-1 truncate"><span class="font-medium text-fg">{{ m.to }}</span> <span class="text-fg-muted">{{ m.type === 'text' ? m.body : `[${m.type}] ${m.body}` }}</span></span>
                        <UiBadge :tone="statusTone[m.status]" :title="m.error || undefined">{{ statusLabel[m.status] ?? m.status }}</UiBadge>
                    </li>
                </ul>
                </template>
            </UiCard>

            <UiCard v-if="server" title="Servidor Evolution API" description="Tu propio servidor con Evolution API v2.3.7. Cada número que se vincule crea ahí una instancia.">
                <form class="grid gap-4 md:grid-cols-2" @submit.prevent="saveServer">
                    <UiField label="URL del servidor" :error="serverForm.errors.base_url" for="evo-url">
                        <UiInput id="evo-url" v-model="serverForm.base_url" placeholder="https://evolution.tudominio.com" class="font-mono" />
                    </UiField>
                    <UiField label="API key global" hint="La variable AUTHENTICATION_API_KEY del servidor." :error="serverForm.errors.api_key" for="evo-key">
                        <UiInput id="evo-key" v-model="serverForm.api_key" type="password" autocomplete="new-password" class="font-mono"
                            :placeholder="server.has_api_key ? 'Guardada · vacío para conservarla' : ''" />
                    </UiField>
                    <div class="flex flex-wrap items-center gap-3 md:col-span-2">
                        <UiButton type="submit" variant="primary" :icon="Server" :loading="serverForm.processing">Guardar y probar</UiButton>
                        <span v-if="server.last_error" class="text-xs text-danger">{{ server.last_error }}</span>
                        <span v-else-if="server.last_checked_at" class="text-xs text-fg-subtle">Probado {{ server.last_checked_at }}</span>
                    </div>
                </form>
            </UiCard>
        </div>

        <!-- Aviso obligatorio antes del QR -->
        <UiModal :show="!!warning" title="Antes de vincular un número" size="md" @close="warning = null">
            <form id="link-form" class="space-y-4" @submit.prevent="confirmLink">
                <div class="flex gap-3 rounded-lg bg-warning-soft p-3 text-sm text-fg">
                    <ShieldAlert class="mt-0.5 h-5 w-5 shrink-0 text-warning" />
                    <div class="space-y-2">
                        <p><strong>Es una conexión no oficial</strong>, igual que abrir WhatsApp Web. No usa la API de WhatsApp Business.</p>
                        <p>Úsala solo para trabajo interno y mensajes puntuales. <strong>No la uses para bots, envíos masivos ni automatizaciones agresivas.</strong></p>
                        <p>Hay un riesgo bajo a moderado de que WhatsApp desconecte o bloquee el número. Para reducirlo, el panel envía de a un mensaje, con pausas al azar y el aviso de «escribiendo…».</p>
                    </div>
                </div>
                <UiField v-if="!warning?.account" label="Nombre para reconocerlo" :error="linkForm.errors.name" for="link-name">
                    <UiInput id="link-name" v-model="linkForm.name" maxlength="100" placeholder="Celular de ventas" />
                </UiField>
                <UiCheckbox v-model="linkForm.accepted_risk" label="Entiendo los riesgos y lo usaré solo para uso personal o interno." />
                <p v-if="linkForm.errors.accepted_risk" class="text-xs text-danger">{{ linkForm.errors.accepted_risk }}</p>
            </form>
            <template #footer>
                <UiButton @click="warning = null">Cancelar</UiButton>
                <UiButton type="submit" form="link-form" variant="primary" :icon="QrCode" :disabled="!canContinue" :loading="linkForm.processing">Mostrar QR</UiButton>
            </template>
        </UiModal>

        <!-- QR -->
        <UiModal :show="!!qrFor" :title="`Vincular «${qrFor?.name ?? ''}»`" size="md" @close="closeQr">
            <div v-if="qr.status === 'connected'" class="flex flex-col items-center gap-2 py-6 text-center">
                <CheckCircle2 class="h-12 w-12 text-success" />
                <p class="font-semibold text-fg">Número vinculado</p>
                <p v-if="qr.phone" class="font-mono text-sm text-fg-muted">+{{ qr.phone }}</p>
            </div>
            <div v-else class="flex flex-col items-center gap-3 text-center">
                <p class="text-sm text-fg-muted">En el teléfono: WhatsApp → Configuración → Dispositivos vinculados → Vincular un dispositivo, y escanea este código.</p>
                <img v-if="qr.qr" :src="qr.qr" alt="Código QR para vincular WhatsApp" class="h-64 w-64 rounded-lg border border-line bg-white p-2" />
                <div v-else class="flex h-64 w-64 items-center justify-center rounded-lg border border-dashed border-line text-sm text-fg-subtle">Generando QR…</div>
                <p v-if="qr.pairing_code" class="text-xs text-fg-subtle">O con número de teléfono, código: <span class="font-mono font-semibold text-fg">{{ qr.pairing_code }}</span></p>
                <p class="text-xs text-fg-subtle">El código se renueva solo cada pocos segundos.</p>
                <p v-if="qr.error" class="text-xs text-danger">{{ qr.error }}</p>
                <p v-else-if="qr.reason && qr.status === 'disconnected'" class="text-xs text-danger">{{ qr.reason }}</p>
            </div>
            <template #footer>
                <UiButton :variant="qr.status === 'connected' ? 'primary' : 'secondary'" @click="closeQr">{{ qr.status === 'connected' ? 'Listo' : 'Cerrar' }}</UiButton>
            </template>
        </UiModal>

        <!-- Mensaje de prueba -->
        <UiModal :show="!!testing" :title="`Prueba desde ${testing?.name ?? ''}`" size="md" @close="testing = null">
            <form id="test-form" class="space-y-4" @submit.prevent="sendTest">
                <UiField label="Número (con código de país)" :error="testForm.errors.to" for="test-to">
                    <UiInput id="test-to" v-model="testForm.to" inputmode="tel" placeholder="51987654321" class="font-mono" />
                </UiField>
                <UiField label="Mensaje" :error="testForm.errors.text" for="test-text">
                    <UiInput id="test-text" v-model="testForm.text" maxlength="4000" />
                </UiField>
                <p class="text-xs text-fg-subtle">Sale por la cola: espera la pausa del número y muestra «escribiendo…» antes de enviarse.</p>
            </form>
            <template #footer>
                <UiButton @click="testing = null">Cancelar</UiButton>
                <UiButton type="submit" form="test-form" variant="primary" :icon="Send" :loading="testForm.processing">Poner en cola</UiButton>
            </template>
        </UiModal>

        <!-- Ajustes -->
        <UiModal :show="!!editing" :title="`Ajustes de ${editing?.name ?? ''}`" size="md" @close="editing = null">
            <form id="edit-form" class="space-y-4" @submit.prevent="saveEdit">
                <UiField label="Nombre" :error="editForm.errors.name" for="acc-name">
                    <UiInput id="acc-name" v-model="editForm.name" maxlength="100" />
                </UiField>
                <div class="grid grid-cols-3 gap-3">
                    <UiField label="Espera mínima (s)" :error="editForm.errors.min_delay_seconds" for="acc-min">
                        <UiInput id="acc-min" v-model.number="editForm.min_delay_seconds" type="number" min="2" max="60" />
                    </UiField>
                    <UiField label="Espera máxima (s)" :error="editForm.errors.max_delay_seconds" for="acc-max">
                        <UiInput id="acc-max" v-model.number="editForm.max_delay_seconds" type="number" min="2" max="120" />
                    </UiField>
                    <UiField label="Envíos al día" :error="editForm.errors.daily_limit" for="acc-limit">
                        <UiInput id="acc-limit" v-model.number="editForm.daily_limit" type="number" min="1" max="1000" />
                    </UiField>
                </div>
                <div>
                    <p class="mb-1.5 text-sm font-medium text-fg">Quién más puede usarlo</p>
                    <p v-if="!team.length" class="text-sm text-fg-subtle">No hay otros usuarios activos.</p>
                    <div v-else class="max-h-56 space-y-1 overflow-y-auto rounded-lg border border-line p-2">
                        <UiCheckbox v-for="u in team" :key="u.id" class="flex" :model-value="editForm.user_ids.includes(u.id)" :label="u.nombre" @update:model-value="toggleUser(u.id)" />
                    </div>
                    <p class="mt-1 text-xs text-fg-subtle">Solo ellos y tú ven sus chats y escriben con él. El administrador no, salvo que lo marques aquí.</p>
                </div>
            </form>
            <template #footer>
                <UiButton @click="editing = null">Cancelar</UiButton>
                <UiButton type="submit" form="edit-form" variant="primary" :loading="editForm.processing">Guardar</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
