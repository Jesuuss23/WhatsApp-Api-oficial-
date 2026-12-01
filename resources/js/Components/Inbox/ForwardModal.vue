<script setup>
import { ref, watch } from 'vue';
import axios from 'axios';
import { Search } from 'lucide-vue-next';
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiAvatar from '@/Components/ui/UiAvatar.vue';

const props = defineProps({ message: { type: Object, required: true }, conversationId: { type: Number, required: true } });
const emit = defineEmits(['close']);

const query = ref('');
const results = ref([]);
const selected = ref([]);
const sending = ref(false);
let timer = null;

watch(query, (q) => {
    clearTimeout(timer);
    if (!q.trim()) return (results.value = []);
    timer = setTimeout(async () => {
        const { data } = await axios.get('/api/contacts/search', { params: { q } });
        results.value = data;
    }, 200);
});

const isSelected = (c) => selected.value.some((s) => s.id === c.id);
function toggle(c) {
    isSelected(c) ? (selected.value = selected.value.filter((s) => s.id !== c.id)) : selected.value.push(c);
}

async function send() {
    sending.value = true;
    try {
        await axios.post(route('chat.forward', { id: props.conversationId }), {
            message_id: props.message.id,
            target_contact_ids: selected.value.map((c) => c.id),
        });
        emit('close');
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <UiModal title="Reenviar mensaje" size="sm" @close="emit('close')">
        <p class="mb-3 line-clamp-2 rounded-lg bg-subtle px-3 py-2 text-xs text-fg-muted">{{ message.body || 'Archivo adjunto' }}</p>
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
        <template #footer>
            <span class="mr-auto text-xs text-fg-subtle">{{ selected.length }} seleccionado(s)</span>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton variant="primary" :disabled="!selected.length" :loading="sending" @click="send">Reenviar</UiButton>
        </template>
    </UiModal>
</template>
