<script setup>
import { ref, watch } from 'vue';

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
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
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
    <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
        <div class="bg-white rounded-lg p-6 w-full max-w-md">
            <h3 class="text-lg font-semibold mb-4">Enviar archivo a chat</h3>
            <p class="text-sm text-gray-600 mb-2">{{ file.nombre_original }}</p>
            <input v-model="search" type="text" placeholder="Buscar contacto..." class="w-full border rounded px-3 py-2 mb-2" />
            <div class="max-h-40 overflow-y-auto border rounded mb-4">
                <div v-for="c in results" :key="c.id" @click="toggleContact(c)"
                    :class="['p-2 cursor-pointer hover:bg-gray-100 flex items-center', selectedContacts.some(sc => sc.id === c.id) ? 'bg-blue-50' : '']">
                    <input type="checkbox" :checked="selectedContacts.some(sc => sc.id === c.id)" class="mr-2" />
                    <span>{{ c.nombre_whatsapp || c.whatsapp_id }}</span>
                </div>
            </div>
            <p v-if="selectedContacts.length" class="text-sm text-gray-600 mb-2">{{ selectedContacts.length }} contacto(s)</p>
            <div class="flex justify-end gap-2">
                <button @click="$emit('close')" class="px-4 py-2 bg-gray-200 rounded">Cancelar</button>
                <button @click="sendToChats" class="px-4 py-2 bg-blue-500 text-white rounded" :disabled="!selectedContacts.length">Enviar</button>
            </div>
        </div>
    </div>
</template>