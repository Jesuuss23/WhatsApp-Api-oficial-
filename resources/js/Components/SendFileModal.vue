<script setup>
import { ref, watch } from 'vue';
import { Search } from 'lucide-vue-next';
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiInput from '@/Components/ui/UiInput.vue';

const props = defineProps({ file: Object });
const emit = defineEmits(['close']);

const search = ref('');
const results = ref([]);
const selectedContacts = ref([]);

watch(search, async (val) => {
    if (!val) { results.value = []; return; }
    const res = await fetch(`/api/contacts/search?q=${encodeURIComponent(val)}`);
    results.value = await res.json();
});

function toggleContact(contact) {
    const idx = selectedContacts.value.findIndex(c => c.id === contact.id);
    idx > -1 ? selectedContacts.value.splice(idx, 1) : selectedContacts.value.push(contact);
}

async function sendToChats() {
    if (!selectedContacts.value.length || !props.file) return;
    const res = await fetch('/files/send-to-chats', {
        method: 'POST',
        headers: {
            'X-XSRF-TOKEN': window.xsrfToken(),
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({
            attachment_id: props.file.id,
            contact_ids: selectedContacts.value.map(c => c.id),
        }),
    });
    if (res.ok) {
        emit('close');
    } else {
        alert('Error al enviar el archivo');
    }
}
</script>
<template>
    <UiModal title="Enviar archivo a chats" :description="file.nombre_original" size="sm" @close="emit('close')">
        <UiInput v-model="search" :icon="Search" placeholder="Buscar contacto" autofocus />
        <ul class="mt-3 max-h-60 divide-y divide-line overflow-y-auto rounded-lg border border-line">
            <li v-for="c in results" :key="c.id">
                <label class="flex cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-subtle">
                    <input type="checkbox" class="ui-checkbox" :checked="selectedContacts.some((sc) => sc.id === c.id)" @change="toggleContact(c)" />
                    <span class="truncate text-fg">{{ c.nombre_whatsapp || c.whatsapp_id }}</span>
                </label>
            </li>
            <li v-if="!results.length" class="px-3 py-6 text-center text-xs text-fg-subtle">{{ search ? 'Sin resultados' : 'Escribe para buscar' }}</li>
        </ul>
        <template #footer>
            <span class="mr-auto text-xs text-fg-subtle">{{ selectedContacts.length }} contacto(s)</span>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton variant="primary" :disabled="!selectedContacts.length" @click="sendToChats">Enviar</UiButton>
        </template>
    </UiModal>
</template>
