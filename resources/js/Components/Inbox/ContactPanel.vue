<script setup>
import { computed, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { AlertTriangle, ArrowLeftRight, Check, CloudCheck, Copy, Megaphone, Pencil, Plus, RefreshCw, ShieldOff, ShoppingBag, Star, StickyNote, Trash2, X } from 'lucide-vue-next';
import UiAvatar from '@/Components/ui/UiAvatar.vue';
import UiBadge from '@/Components/ui/UiBadge.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiSelect from '@/Components/ui/UiSelect.vue';
import UiSwitch from '@/Components/ui/UiSwitch.vue';
import UiTag from '@/Components/ui/UiTag.vue';
import UiTextarea from '@/Components/ui/UiTextarea.vue';
import TagPicker from '@/Components/Inbox/TagPicker.vue';
import { dateShort, money, relative, statusOf } from '@/lib/format';

/** Columna derecha: ficha del cliente con asignación, etiquetas, pedidos y notas. */
const props = defineProps({
    active: { type: Object, required: true },
    panel: { type: Object, default: null },
    agents: { type: Array, default: () => [] },
    aiOn: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'toggle-ai', 'assigned', 'tags', 'new-order', 'renamed']);

const notes = ref([...(props.panel?.notes ?? [])]);
watch(() => props.panel?.notes, (v) => (notes.value = [...(v ?? [])]));
const noteText = ref('');
const savingNote = ref(false);
const showTags = ref(false);
const copied = ref(false);
const assignee = ref(props.active.asignado_id ?? null);
watch(() => props.active.asignado_id, (v) => (assignee.value = v ?? null));

async function assign(value) {
    assignee.value = value;
    const { data } = await axios.post(route('chat.assign', props.active.id), { user_id: value });
    emit('assigned', data);
}

async function addNote() {
    if (!noteText.value.trim()) return;
    savingNote.value = true;
    try {
        const { data } = await axios.post(route('contacts.notes.store', props.active.contact_id), { body: noteText.value });
        notes.value.unshift(data.note);
        noteText.value = '';
    } finally {
        savingNote.value = false;
    }
}

async function removeNote(note) {
    if (!confirm('¿Borrar esta nota?')) return;
    await axios.delete(route('contacts.notes.destroy', note.id));
    notes.value = notes.value.filter((n) => n.id !== note.id);
}

const canPrivacy = (usePage().props.auth?.abilities || []).includes('privacy.manage');
async function anonymize() {
    const typed = prompt('Esto borra para siempre los mensajes, archivos, notas y datos personales de este cliente. Los pedidos quedan sin nombre ni dirección.\n\nEscribe ANONIMIZAR para confirmar:');
    if (typed !== 'ANONIMIZAR') return;
    await axios.post(route('contacts.anonymize', props.active.contact_id), { confirm: typed });
    router.visit(route('chat.index'));
}

const marketing = ref(props.panel?.contact?.marketing ?? true);
watch(() => props.panel?.contact?.marketing, (v) => (marketing.value = v ?? true));
async function toggleMarketing(value) {
    marketing.value = value;
    try {
        await axios.put(route('contacts.marketing', props.active.contact_id), { subscribed: value });
    } catch {
        marketing.value = !value;
    }
}

// Nombre que le pone el equipo: si se deja vacío vuelve el de WhatsApp. Se sincroniza con Google Contacts si está activo.
const editingName = ref(false);
const nameText = ref('');
const savingName = ref(false);
const nameError = ref('');
const google = ref(props.panel?.contact?.google ?? null);
watch(() => props.panel?.contact?.google, (v) => (google.value = v ?? null));
const canRename = computed(() => (props.active.channel ?? 'whatsapp') !== 'group');

function startRename() {
    nameText.value = props.panel?.contact?.nombre_personalizado ?? '';
    nameError.value = '';
    editingName.value = true;
}

async function saveName() {
    savingName.value = true;
    nameError.value = '';
    try {
        const { data } = await axios.put(route('contacts.name', props.active.contact_id), { name: nameText.value });
        if (props.panel?.contact) props.panel.contact.nombre_personalizado = data.nombre_personalizado;
        emit('renamed', data);
        editingName.value = false;
        if (google.value) google.value = { ...google.value, error: null, pending: true };
    } catch (e) {
        nameError.value = e.response?.data?.errors?.name?.[0] ?? 'No se pudo guardar el nombre.';
    } finally {
        savingName.value = false;
    }
}

async function retryGoogle() {
    await axios.post(route('contacts.google-retry', props.active.contact_id));
    google.value = { ...google.value, error: null, pending: true };
}

async function copyPhone() {
    await navigator.clipboard?.writeText('+' + props.active.whatsapp_id);
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
}
</script>

<template>
    <aside class="flex h-full min-h-0 flex-col bg-surface" aria-label="Ficha del cliente">
        <div class="flex h-14 shrink-0 items-center justify-between border-b border-line px-4">
            <h2 class="text-sm font-semibold text-fg">Ficha del cliente</h2>
            <UiButton size="sm" variant="ghost" icon-only :icon="X" aria-label="Cerrar ficha" @click="emit('close')" />
        </div>

        <div class="min-h-0 flex-1 space-y-6 overflow-y-auto p-4">
            <div class="flex flex-col items-center text-center">
                <UiAvatar :name="active.contact_name" size="lg" />
                <form v-if="editingName" class="mt-2 flex w-full items-center gap-1.5" @submit.prevent="saveName">
                    <UiInput v-model="nameText" size="sm" class="flex-1" maxlength="100" :placeholder="panel?.contact?.nombre_whatsapp || 'Nombre del cliente'" aria-label="Nombre del cliente" autofocus @keydown.esc="editingName = false" />
                    <UiButton size="sm" variant="primary" icon-only :icon="Check" type="submit" :loading="savingName" aria-label="Guardar nombre" />
                    <UiButton size="sm" variant="ghost" icon-only :icon="X" aria-label="Cancelar" @click="editingName = false" />
                </form>
                <p v-if="editingName && nameError" class="mt-1 text-2xs text-danger">{{ nameError }}</p>
                <p v-if="editingName" class="mt-1 text-2xs text-fg-subtle">Déjalo vacío para usar el nombre de WhatsApp.</p>
                <div v-else class="mt-2 flex items-center gap-1">
                    <p class="text-base font-semibold text-fg">{{ active.contact_name }}</p>
                    <UiButton v-if="canRename && panel" size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar nombre" title="Editar nombre" @click="startRename" />
                </div>
                <p v-if="active.channel === 'group'" class="mt-0.5 text-xs text-fg-subtle">Grupo de WhatsApp</p>
                <p v-else-if="(active.channel ?? 'whatsapp') !== 'whatsapp'" class="mt-0.5 text-xs text-fg-subtle">Cliente de {{ active.channel === 'instagram' ? 'Instagram' : 'Messenger' }}</p>
                <button v-else type="button" class="mt-0.5 inline-flex items-center gap-1 font-mono text-xs text-fg-subtle hover:text-fg" @click="copyPhone">
                    +{{ active.whatsapp_id }} <Copy class="h-3 w-3" />
                    <span v-if="copied" class="font-sans text-success">Copiado</span>
                </button>
                <p v-if="panel?.stats?.first_seen" class="mt-1 text-2xs text-fg-subtle">Cliente desde {{ dateShort(panel.stats.first_seen) }}</p>
                <p v-if="google && google.error" class="mt-1 inline-flex items-center gap-1 text-2xs text-warning" :title="google.error">
                    <AlertTriangle class="h-3 w-3" /> No se pudo guardar en Google Contacts
                    <button type="button" class="inline-flex items-center gap-0.5 font-medium underline" @click="retryGoogle"><RefreshCw class="h-3 w-3" /> Reintentar</button>
                </p>
                <p v-else-if="google && google.pending" class="mt-1 text-2xs text-fg-subtle">Guardando en Google Contacts…</p>
                <p v-else-if="google && google.synced" class="mt-1 inline-flex items-center gap-1 text-2xs text-fg-subtle"><CloudCheck class="h-3 w-3" /> En Google Contacts</p>
            </div>

            <div v-if="panel" class="grid grid-cols-3 divide-x divide-line rounded-xl border border-line text-center">
                <div class="px-2 py-2.5">
                    <p class="text-base font-semibold text-fg tabular-nums">{{ panel.stats.orders }}</p>
                    <p class="text-2xs text-fg-subtle">Pedidos</p>
                </div>
                <div class="px-2 py-2.5">
                    <p class="truncate text-base font-semibold text-fg tabular-nums">{{ money(panel.stats.spent, 0) }}</p>
                    <p class="text-2xs text-fg-subtle">Comprado</p>
                </div>
                <div class="px-2 py-2.5">
                    <p class="text-base font-semibold text-fg tabular-nums">{{ panel.stats.conversations }}</p>
                    <p class="text-2xs text-fg-subtle">Chats</p>
                </div>
            </div>

            <section class="space-y-3">
                <div class="flex items-center justify-between">
                    <h3 class="text-2xs font-semibold uppercase tracking-wide text-fg-subtle">Atención</h3>
                    <span v-if="panel?.stage" class="text-2xs text-fg-subtle" title="Hasta dónde llegó esta conversación">
                        Etapa: <span class="font-semibold text-fg">{{ panel.stage.label }}</span><span v-if="panel.stage.by"> · {{ panel.stage.by === 'ia' ? 'IA' : 'asesor' }}</span>
                    </span>
                </div>
                <p v-if="active.channel === 'group'" class="text-sm text-fg-muted">En los grupos responde el equipo: la IA y los flujos no intervienen.</p>
                <UiSwitch v-else :model-value="aiOn" label="Responde la IA" :description="aiOn ? 'La IA contesta los mensajes nuevos.' : 'Solo responden los asesores.'" @update:model-value="emit('toggle-ai')" />
                <div>
                    <label class="mb-1 block text-xs text-fg-muted" for="assignee">Asesor asignado</label>
                    <UiSelect id="assignee" :model-value="assignee" size="sm" @update:model-value="assign">
                        <option :value="null">Sin asignar</option>
                        <option v-for="a in agents" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </UiSelect>
                </div>
            </section>

            <section class="space-y-2">
                <div class="flex items-center justify-between">
                    <h3 class="text-2xs font-semibold uppercase tracking-wide text-fg-subtle">Etiquetas</h3>
                    <UiButton size="xs" variant="ghost" :icon="Pencil" @click="showTags = true">Editar</UiButton>
                </div>
                <div v-if="active.tags?.length" class="flex flex-wrap gap-1.5">
                    <UiTag v-for="t in active.tags" :key="t.id" :color="t.color_hex">{{ t.nombre }}</UiTag>
                </div>
                <p v-else class="text-xs text-fg-subtle">Sin etiquetas.</p>
            </section>

            <section v-if="panel" class="space-y-2">
                <div class="flex items-center justify-between">
                    <h3 class="text-2xs font-semibold uppercase tracking-wide text-fg-subtle">Pedidos</h3>
                    <UiButton size="xs" variant="ghost" :icon="Plus" @click="emit('new-order')">Nuevo</UiButton>
                </div>
                <ul v-if="panel.orders.length" class="space-y-2">
                    <li v-for="o in panel.orders" :key="o.id" class="rounded-lg border border-line p-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-medium text-fg">#{{ o.id }} · {{ money(o.total) }}</span>
                            <UiBadge size="xs" :tone="statusOf(o.status).tone">{{ o.status_label }}</UiBadge>
                        </div>
                        <p class="mt-1 line-clamp-2 text-2xs text-fg-subtle">{{ o.details }}</p>
                        <p v-if="o.fulfillment" :class="['mt-1 flex items-center gap-1 text-2xs', o.fulfillment_cancelled ? 'text-danger' : 'text-accent']" :title="o.fulfillment_note || ''">
                            <ArrowLeftRight class="h-3 w-3 shrink-0" />
                            <span class="truncate">{{ o.fulfillment }}<template v-if="o.fulfillment_note"> · {{ o.fulfillment_note }}</template></span>
                        </p>
                        <p class="mt-1 flex items-center gap-2 text-2xs text-fg-subtle">
                            <span>{{ relative(o.created_at) }}</span>
                            <span v-if="o.external_ref" class="font-mono" title="Número en tu otro sistema">{{ o.external_ref }}</span>
                            <span v-if="o.rating" :class="['ml-auto inline-flex items-center gap-0.5 font-medium', o.rating <= 2 ? 'text-danger' : 'text-warning']"><Star class="h-3 w-3 fill-current" />{{ o.rating }}/5</span>
                        </p>
                    </li>
                </ul>
                <p v-else class="flex items-center gap-2 text-xs text-fg-subtle"><ShoppingBag class="h-3.5 w-3.5" /> Todavía no compró.</p>
            </section>

            <section v-if="active.channel !== 'group'" class="space-y-1.5">
                <h3 class="text-2xs font-semibold uppercase tracking-wide text-fg-subtle">Campañas</h3>
                <UiSwitch :model-value="marketing" size="sm" label="Recibe promociones" @update:model-value="toggleMarketing" />
                <p v-if="!marketing" class="flex items-start gap-1.5 text-2xs text-fg-subtle">
                    <Megaphone class="mt-px h-3 w-3 shrink-0" />
                    {{ panel?.contact?.opt_out_source === 'whatsapp' ? 'Pidió la baja escribiendo BAJA.' : 'Dado de baja desde el panel.' }} Sigue recibiendo los avisos de sus pedidos.
                </p>
            </section>

            <section class="space-y-2">
                <h3 class="text-2xs font-semibold uppercase tracking-wide text-fg-subtle">Notas internas</h3>
                <UiTextarea v-model="noteText" rows="2" placeholder="Escribe una nota para el equipo (el cliente no la ve)" @keydown.ctrl.enter="addNote" @keydown.meta.enter="addNote" />
                <div class="flex justify-end">
                    <UiButton size="xs" variant="secondary" :icon="StickyNote" :disabled="!noteText.trim()" :loading="savingNote" @click="addNote">Guardar nota</UiButton>
                </div>
                <ul class="space-y-2">
                    <li v-for="n in notes" :key="n.id" class="group rounded-lg bg-warning-soft/60 p-2.5">
                        <p class="whitespace-pre-wrap text-xs text-fg">{{ n.body }}</p>
                        <div class="mt-1 flex items-center gap-2 text-2xs text-fg-subtle">
                            <span>{{ n.author }} · {{ relative(n.created_at) }}</span>
                            <button v-if="n.mine" type="button" class="ml-auto opacity-0 hover:text-danger group-hover:opacity-100" aria-label="Borrar nota" @click="removeNote(n)">
                                <Trash2 class="h-3 w-3" />
                            </button>
                        </div>
                    </li>
                </ul>
            </section>

            <section v-if="canPrivacy && !String(active.whatsapp_id || '').startsWith('anon-')" class="border-t border-line pt-3">
                <UiButton size="xs" variant="danger-soft" :icon="ShieldOff" @click="anonymize">Borrar datos personales</UiButton>
                <p class="mt-1 text-2xs text-fg-subtle">Para pedidos de borrado (Ley 29733).</p>
            </section>
        </div>

        <TagPicker v-if="showTags" :contact-id="active.contact_id" :selected="active.tags || []" @close="showTags = false" @saved="(t) => emit('tags', t)" />
    </aside>
</template>
