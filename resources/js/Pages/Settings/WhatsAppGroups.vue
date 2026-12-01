<script setup>
import { ref } from 'vue';
import axios from 'axios';
import { router, useForm } from '@inertiajs/vue3';
import { Check, Copy, MessagesSquare, Pencil, Plus, RefreshCw, Send, Trash2, UserMinus, UsersRound, X } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSelect, UiSwitch, UiTextarea } from '@/Components/ui';

const props = defineProps({
    groups: Array,
    lines: Array,
    deletedCount: Number,
    maxParticipants: Number,
});

const tone = { creating: 'warning', active: 'success', suspended: 'danger', failed: 'danger' };

const copied = ref('');
async function copy(value, key) {
    try {
        await navigator.clipboard.writeText(value);
        copied.value = key;
        setTimeout(() => (copied.value = ''), 1500);
    } catch {
        /* sin permiso de portapapeles: el enlace sigue a la vista */
    }
}

// Crear y editar
const editing = ref(null); // {} = nuevo
const form = useForm({ subject: '', description: '', approval_required: false, whatsapp_account_id: null });
function open(group = null) {
    editing.value = group ?? {};
    form.defaults({
        subject: group?.subject ?? '',
        description: group?.description ?? '',
        approval_required: group?.approval_required ?? false,
        whatsapp_account_id: props.lines[0]?.id ?? null,
    });
    form.reset();
    form.clearErrors();
}
function save() {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    editing.value?.id ? form.put(route('groups.update', editing.value.id), opts) : form.post(route('groups.store'), opts);
}

const busy = ref('');
function act(key, method, url, data = {}) {
    busy.value = key;
    router[method](url, data, { preserveScroll: true, onFinish: () => (busy.value = '') });
}
const sync = (g) => act(`sync-${g.id}`, 'post', route('groups.sync', g.id));
function resetLink(g) {
    if (confirm('¿Crear un enlace nuevo? El enlace actual dejará de funcionar.')) act(`link-${g.id}`, 'post', route('groups.link', g.id));
}
function removeParticipant(g, p) {
    if (confirm(`¿Sacar a ${p.name || '+' + p.wa_id} del grupo?`)) act(`rm-${g.id}-${p.wa_id}`, 'post', route('groups.remove', g.id), { wa_id: p.wa_id });
}
const answer = (g, r, approve) => act(`req-${r.id}`, 'post', route('groups.requests', g.id), { id: r.id, approve });
function remove(g) {
    const msg = g.group_id
        ? `¿Eliminar «${g.subject}» en WhatsApp? Se saca a todos y no se puede deshacer. El historial queda en la bandeja.`
        : `¿Quitar «${g.subject}» de la lista?`;
    if (confirm(msg)) act(`del-${g.id}`, 'delete', route('groups.destroy', g.id));
}

// Invitar a un cliente
const inviting = ref(null);
const q = ref('');
const results = ref([]);
let timer = null;
function openInvite(g) {
    inviting.value = g;
    q.value = '';
    results.value = [];
}
function search() {
    clearTimeout(timer);
    if (q.value.trim().length < 2) {
        results.value = [];
        return;
    }
    timer = setTimeout(async () => {
        try {
            const { data } = await axios.get('/api/contacts/search', { params: { q: q.value.trim() } });
            results.value = data.filter((c) => (c.channel ?? 'whatsapp') === 'whatsapp');
        } catch {
            results.value = [];
        }
    }, 250);
}
function invite(contact) {
    const g = inviting.value;
    act(`inv-${contact.id}`, 'post', route('groups.invite', g.id), { contact_id: contact.id });
    inviting.value = null;
}
</script>

<template>
    <AuthenticatedLayout title="Grupos de WhatsApp">
        <PageHeader title="Grupos de WhatsApp" description="Crea grupos pequeños desde tu número oficial y atiéndelos en la bandeja como un chat más.">
            <UiButton variant="primary" :icon="Plus" @click="open()">Nuevo grupo</UiButton>
        </PageHeader>

        <div class="mx-auto max-w-5xl space-y-4">
            <UiAlert tone="info">
                Requiere la insignia de cuenta oficial (OBA). Cada grupo admite hasta {{ maxParticipants }} personas, que entran solo con el enlace de invitación. Se puede enviar texto, archivos y plantillas aprobadas;
                no se pueden enviar botones ni listas, ni editar o borrar mensajes. WhatsApp cobra cada mensaje por cada persona del grupo que lo recibe.
            </UiAlert>

            <UiCard v-if="!groups.length" :padded="false">
                <UiEmpty :icon="UsersRound" title="Aún no hay grupos" description="Pulsa «Nuevo grupo». WhatsApp confirma la creación en unos segundos y te da el enlace de invitación." />
            </UiCard>

            <UiCard v-for="g in groups" :key="g.id">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="flex flex-wrap items-center gap-2 font-semibold text-fg">
                            {{ g.subject }}
                            <UiBadge :tone="tone[g.status] ?? 'neutral'" dot>{{ g.status_label }}</UiBadge>
                            <UiBadge v-if="g.approval_required">Con aprobación</UiBadge>
                        </p>
                        <p class="mt-0.5 text-xs text-fg-subtle">
                            {{ g.participants.length }} de {{ maxParticipants }} personas<template v-if="g.line"> · {{ g.line }}</template> · creado {{ g.created_at }}
                        </p>
                        <p v-if="g.description" class="mt-1 line-clamp-2 text-sm text-fg-muted">{{ g.description }}</p>
                        <p v-if="g.last_error" class="mt-1 text-xs text-danger">{{ g.last_error }}</p>
                    </div>
                    <div class="flex flex-wrap gap-1">
                        <UiButton v-if="g.group_id && g.status !== 'failed'" size="sm" variant="ghost" :icon="MessagesSquare" :href="route('groups.chat', g.id)">Abrir chat</UiButton>
                        <UiButton size="sm" variant="ghost" :icon="RefreshCw" :loading="busy === `sync-${g.id}`" @click="sync(g)">Actualizar</UiButton>
                        <UiButton v-if="g.status === 'active'" size="sm" variant="ghost" :icon="Pencil" @click="open(g)">Editar</UiButton>
                        <UiButton size="sm" variant="ghost" :icon="Trash2" icon-only :aria-label="`Eliminar ${g.subject}`" :loading="busy === `del-${g.id}`" @click="remove(g)" />
                    </div>
                </div>

                <div v-if="g.status === 'active'" class="mt-4 grid gap-4 md:grid-cols-2">
                    <UiField label="Enlace de invitación">
                        <div class="flex gap-2">
                            <UiInput :model-value="g.invite_link || 'Pulsa «Actualizar» para traerlo'" readonly class="min-w-0 flex-1 font-mono" />
                            <UiButton :icon="Copy" :disabled="!g.invite_link" @click="copy(g.invite_link, `link-${g.id}`)">{{ copied === `link-${g.id}` ? 'Copiado' : 'Copiar' }}</UiButton>
                        </div>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <UiButton size="sm" :icon="Send" :disabled="!g.invite_link || g.participants.length >= maxParticipants" @click="openInvite(g)">Enviar a un cliente</UiButton>
                            <UiButton size="sm" variant="ghost" :icon="RefreshCw" :loading="busy === `link-${g.id}`" @click="resetLink(g)">Enlace nuevo</UiButton>
                        </div>
                    </UiField>

                    <div>
                        <p class="mb-1.5 text-sm font-medium text-fg">Participantes</p>
                        <p v-if="!g.participants.length" class="text-sm text-fg-subtle">Nadie ha entrado todavía.</p>
                        <ul v-else class="divide-y divide-line rounded-lg border border-line">
                            <li v-for="p in g.participants" :key="p.wa_id" class="flex items-center justify-between gap-2 px-3 py-1.5 text-sm">
                                <span class="min-w-0 truncate"><span class="text-fg">{{ p.name || 'Sin nombre' }}</span> <span class="font-mono text-xs text-fg-subtle">+{{ p.wa_id }}</span></span>
                                <UiButton size="xs" variant="ghost" :icon="UserMinus" icon-only :aria-label="`Sacar a ${p.name || p.wa_id}`" :loading="busy === `rm-${g.id}-${p.wa_id}`" @click="removeParticipant(g, p)" />
                            </li>
                        </ul>

                        <template v-if="g.join_requests.length">
                            <p class="mb-1.5 mt-3 text-sm font-medium text-fg">Quieren entrar</p>
                            <ul class="divide-y divide-line rounded-lg border border-warning/40 bg-warning-soft/40">
                                <li v-for="r in g.join_requests" :key="r.id" class="flex items-center justify-between gap-2 px-3 py-1.5 text-sm">
                                    <span class="font-mono text-xs text-fg">+{{ r.wa_id }}</span>
                                    <span class="flex gap-1">
                                        <UiButton size="xs" :icon="Check" :loading="busy === `req-${r.id}`" @click="answer(g, r, true)">Aprobar</UiButton>
                                        <UiButton size="xs" variant="ghost" :icon="X" @click="answer(g, r, false)">Rechazar</UiButton>
                                    </span>
                                </li>
                            </ul>
                        </template>
                    </div>
                </div>
                <p v-else-if="g.status === 'creating'" class="mt-3 text-xs text-fg-subtle">
                    Esperando que WhatsApp confirme el grupo. Si tarda más de un minuto, pulsa «Actualizar» y revisa que el webhook tenga suscrito el campo <code>group_lifecycle_update</code>.
                </p>
            </UiCard>

            <UiCard title="Avisos que hay que activar en Meta" description="Meta for Developers → tu app → WhatsApp → Configuración → Webhooks. Usa la misma URL que ya tienes para WhatsApp.">
                <p class="text-sm text-fg-muted">
                    Suscribe los campos <code>group_lifecycle_update</code>, <code>group_participants_update</code>, <code>group_settings_update</code> y <code>group_status_update</code>.
                    Sin ellos el grupo no pasa a «Activo» solo y no se ve quién entra o sale (puedes usar «Actualizar» para traerlo a mano).
                </p>
                <p v-if="deletedCount" class="mt-2 text-xs text-fg-subtle">{{ deletedCount }} grupo(s) eliminado(s): su historial sigue en la bandeja.</p>
            </UiCard>
        </div>

        <UiModal :show="!!editing" :title="editing?.id ? `Editar ${editing.subject}` : 'Nuevo grupo de WhatsApp'" size="md" @close="editing = null">
            <form id="group-form" class="space-y-4" @submit.prevent="save">
                <UiField label="Nombre del grupo" :error="form.errors.subject" for="group-subject">
                    <UiInput id="group-subject" v-model="form.subject" maxlength="128" />
                </UiField>
                <UiField label="Descripción (opcional)" :error="form.errors.description" for="group-desc">
                    <UiTextarea id="group-desc" v-model="form.description" maxlength="2048" rows="3" />
                </UiField>
                <template v-if="!editing?.id">
                    <UiSwitch v-model="form.approval_required" label="Aprobar a quien quiera entrar" description="Si está apagado, cualquiera con el enlace entra al momento." />
                    <UiField v-if="lines.length > 1" label="Número que crea el grupo" :error="form.errors.whatsapp_account_id" for="group-line">
                        <UiSelect id="group-line" v-model="form.whatsapp_account_id">
                            <option v-for="l in lines" :key="l.id" :value="l.id">{{ l.name }}</option>
                        </UiSelect>
                    </UiField>
                </template>
            </form>
            <template #footer>
                <UiButton @click="editing = null">Cancelar</UiButton>
                <UiButton type="submit" form="group-form" variant="primary" :loading="form.processing">{{ editing?.id ? 'Guardar' : 'Crear grupo' }}</UiButton>
            </template>
        </UiModal>

        <UiModal :show="!!inviting" :title="`Invitar a «${inviting?.subject ?? ''}»`" size="md" @close="inviting = null">
            <p class="mb-3 text-sm text-fg-muted">Le llega el enlace por su chat de WhatsApp. Solo funciona si el cliente te escribió en las últimas 24 horas.</p>
            <UiInput v-model="q" placeholder="Busca por nombre o número" autofocus @input="search" />
            <ul v-if="results.length" class="mt-3 max-h-72 divide-y divide-line overflow-y-auto rounded-lg border border-line">
                <li v-for="c in results" :key="c.id">
                    <button type="button" class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-subtle" @click="invite(c)">
                        <span class="truncate text-fg">{{ c.nombre_whatsapp || 'Sin nombre' }}</span>
                        <span class="font-mono text-xs text-fg-subtle">+{{ c.whatsapp_id }}</span>
                    </button>
                </li>
            </ul>
            <p v-else-if="q.trim().length >= 2" class="mt-3 text-sm text-fg-subtle">Sin resultados.</p>
        </UiModal>
    </AuthenticatedLayout>
</template>
