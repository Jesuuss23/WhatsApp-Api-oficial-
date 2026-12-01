<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import { QrCode, Search, Smartphone, UsersRound, X } from 'lucide-vue-next';
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiAvatar from '@/Components/ui/UiAvatar.vue';
import UiSelect from '@/Components/ui/UiSelect.vue';
import { useAbilities } from '@/composables/useAbilities';

const props = defineProps({ message: { type: Object, required: true }, conversationId: { type: Number, required: true } });
const emit = defineEmits(['close']);
const { can } = useAbilities();

// «official»: a un contacto por la API oficial. «personal»: por un número vinculado por QR (Evolution).
const mode = ref('official');
const canPersonal = computed(() => can('personal_whatsapp'));
const error = ref('');
const notice = ref('');
const sending = ref(false);

// --- API oficial
const query = ref('');
const results = ref([]);
const selected = ref([]);
let timer = null;
watch(query, (q) => {
    clearTimeout(timer);
    if (!q.trim()) return (results.value = []);
    timer = setTimeout(async () => {
        const { data } = await axios.get('/api/contacts/search', { params: { q } });
        results.value = data.filter((c) => (c.channel ?? 'whatsapp') === 'whatsapp');
    }, 200);
});
const isSelected = (c) => selected.value.some((s) => s.id === c.id);
function toggle(c) {
    isSelected(c) ? (selected.value = selected.value.filter((s) => s.id !== c.id)) : selected.value.push(c);
}

// --- WhatsApp personal
const MAX_PERSONAL = 5;
const accounts = ref(null); // null = sin cargar
const accountId = ref(null);
const chatQuery = ref('');
const chats = ref([]);
const pickedChats = ref([]);
const numbers = ref([]);
const numberInput = ref('');
const personalCount = computed(() => pickedChats.value.length + numbers.value.length);

async function loadAccounts() {
    if (accounts.value !== null) return;
    try {
        const { data } = await axios.get(route('personal-whatsapp.available'));
        accounts.value = data;
        accountId.value = data[0]?.id ?? null;
    } catch {
        accounts.value = [];
    }
}
watch(mode, (m) => {
    error.value = '';
    if (m === 'personal') loadAccounts();
});

let chatTimer = null;
async function searchChats() {
    if (!accountId.value) return (chats.value = []);
    const { data } = await axios.get(route('personal-whatsapp.chats', accountId.value), { params: { q: chatQuery.value.trim() } });
    chats.value = data;
}
watch(chatQuery, () => {
    clearTimeout(chatTimer);
    chatTimer = setTimeout(searchChats, 200);
});
watch(accountId, () => {
    pickedChats.value = [];
    searchChats();
});
const isPicked = (c) => pickedChats.value.some((p) => p.id === c.id);
function togglePick(c) {
    if (isPicked(c)) return (pickedChats.value = pickedChats.value.filter((p) => p.id !== c.id));
    if (personalCount.value < MAX_PERSONAL) pickedChats.value.push(c);
}
function addNumber() {
    const n = numberInput.value.replace(/[^\d+]/g, '');
    if (n.replace(/\D/g, '').length < 8 || personalCount.value >= MAX_PERSONAL || numbers.value.includes(n)) return;
    numbers.value.push(n);
    numberInput.value = '';
}

const canSend = computed(() => (mode.value === 'official' ? selected.value.length > 0 : !!accountId.value && personalCount.value > 0));

async function send() {
    sending.value = true;
    error.value = '';
    try {
        if (mode.value === 'official') {
            await axios.post(route('chat.forward', { id: props.conversationId }), {
                message_id: props.message.id,
                target_contact_ids: selected.value.map((c) => c.id),
            });
            emit('close');
        } else {
            const { data } = await axios.post(route('personal-whatsapp.forward'), {
                message_id: props.message.id,
                account_id: accountId.value,
                chat_ids: pickedChats.value.map((c) => c.id),
                numbers: numbers.value,
            });
            notice.value = data.message;
            setTimeout(() => emit('close'), 1200);
        }
    } catch (e) {
        error.value = e.response?.data?.message ?? 'No se pudo reenviar.';
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <UiModal title="Reenviar mensaje" size="sm" @close="emit('close')">
        <p class="mb-3 line-clamp-2 rounded-lg bg-subtle px-3 py-2 text-xs text-fg-muted">{{ message.body || 'Archivo adjunto' }}</p>

        <div v-if="canPersonal" class="mb-3 grid grid-cols-2 gap-1 rounded-lg bg-subtle p-1 text-xs font-medium" role="tablist">
            <button type="button" role="tab" :aria-selected="mode === 'official'" :class="['flex items-center justify-center gap-1.5 rounded-md px-2 py-1.5', mode === 'official' ? 'bg-surface text-fg shadow-sm' : 'text-fg-muted']" @click="mode = 'official'">
                <Smartphone class="h-3.5 w-3.5" /> API oficial
            </button>
            <button type="button" role="tab" :aria-selected="mode === 'personal'" :class="['flex items-center justify-center gap-1.5 rounded-md px-2 py-1.5', mode === 'personal' ? 'bg-surface text-fg shadow-sm' : 'text-fg-muted']" @click="mode = 'personal'">
                <QrCode class="h-3.5 w-3.5" /> WhatsApp personal
            </button>
        </div>

        <template v-if="mode === 'official'">
            <UiInput v-model="query" :icon="Search" placeholder="Buscar contacto" autofocus />
            <ul class="mt-3 max-h-60 divide-y divide-line overflow-y-auto rounded-lg border border-line">
                <li v-for="c in results" :key="c.id">
                    <label class="flex cursor-pointer items-center gap-3 px-3 py-2 hover:bg-subtle">
                        <input type="checkbox" class="ui-checkbox" :checked="isSelected(c)" @change="toggle(c)" />
                        <UiAvatar :name="c.nombre_whatsapp || c.whatsapp_id" size="xs" />
                        <span class="flex-1 truncate text-sm text-fg">{{ c.nombre_whatsapp || c.whatsapp_id }}</span>
                    </label>
                </li>
                <li v-if="!results.length" class="px-3 py-6 text-center text-xs text-fg-subtle">{{ query ? 'Sin resultados' : 'Escribe para buscar' }}</li>
            </ul>
            <p class="mt-2 text-2xs text-fg-subtle">Si pasaron más de 24 h desde el último mensaje del contacto, WhatsApp solo acepta plantillas.</p>
        </template>

        <template v-else>
            <p v-if="accounts === null" class="py-6 text-center text-xs text-fg-subtle">Cargando números…</p>
            <p v-else-if="!accounts.length" class="rounded-lg bg-subtle px-3 py-4 text-center text-xs text-fg-muted">
                No tienes números personales conectados. Vincúlalos en «WhatsApp personal (QR)».
            </p>
            <div v-else class="space-y-3">
                <UiSelect v-if="accounts.length > 1" v-model="accountId" size="sm" aria-label="Número personal">
                    <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}{{ a.phone ? ` (+${a.phone})` : '' }}</option>
                </UiSelect>
                <p v-else class="text-xs text-fg-muted">Sale por <strong class="text-fg">{{ accounts[0].name }}</strong>{{ accounts[0].phone ? ` (+${accounts[0].phone})` : '' }}</p>

                <UiInput v-model="chatQuery" :icon="Search" placeholder="Buscar chat o grupo" />
                <ul class="max-h-48 divide-y divide-line overflow-y-auto rounded-lg border border-line">
                    <li v-for="c in chats" :key="c.id">
                        <label class="flex cursor-pointer items-center gap-3 px-3 py-2 hover:bg-subtle">
                            <input type="checkbox" class="ui-checkbox" :checked="isPicked(c)" :disabled="!isPicked(c) && personalCount >= MAX_PERSONAL" @change="togglePick(c)" />
                            <UsersRound v-if="c.is_group" class="h-4 w-4 shrink-0 text-fg-subtle" />
                            <UiAvatar v-else :name="c.name" size="xs" />
                            <span class="flex-1 truncate text-sm text-fg">{{ c.name }}</span>
                        </label>
                    </li>
                    <li v-if="!chats.length" class="px-3 py-4 text-center text-xs text-fg-subtle">
                        {{ chatQuery ? 'Sin resultados' : 'Sin chats sincronizados. Escribe un número abajo o sincroniza en «WhatsApp personal».' }}
                    </li>
                </ul>

                <div class="flex gap-2">
                    <UiInput v-model="numberInput" inputmode="tel" placeholder="O escribe un número: 51987654321" class="min-w-0 flex-1 font-mono" @keydown.enter.prevent="addNumber" />
                    <UiButton size="sm" :disabled="personalCount >= MAX_PERSONAL" @click="addNumber">Agregar</UiButton>
                </div>
                <div v-if="numbers.length" class="flex flex-wrap gap-1.5">
                    <span v-for="n in numbers" :key="n" class="inline-flex items-center gap-1 rounded-full bg-subtle px-2 py-0.5 font-mono text-xs text-fg">
                        {{ n }}
                        <button type="button" :aria-label="`Quitar ${n}`" class="text-fg-subtle hover:text-fg" @click="numbers = numbers.filter((x) => x !== n)"><X class="h-3 w-3" /></button>
                    </span>
                </div>
                <p class="text-2xs text-fg-subtle">Máximo {{ MAX_PERSONAL }} destinos. Sale de a uno, con pausas y «escribiendo…». Queda una nota interna en este chat.</p>
            </div>
        </template>

        <p v-if="error" class="mt-2 text-xs text-danger">{{ error }}</p>
        <p v-if="notice" class="mt-2 text-xs text-success">{{ notice }}</p>

        <template #footer>
            <span class="mr-auto text-xs text-fg-subtle">{{ mode === 'official' ? selected.length : personalCount }} seleccionado(s)</span>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton variant="primary" :disabled="!canSend" :loading="sending" @click="send">Reenviar</UiButton>
        </template>
    </UiModal>
</template>
