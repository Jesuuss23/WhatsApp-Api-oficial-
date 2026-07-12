<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, Link, router } from '@inertiajs/vue3';
import { ref, watch, nextTick, onMounted } from 'vue';

const props = defineProps({
    conversation: Object,
    messages: Array,
    contactTags: Array,
});

const form = useForm({
    message: '',
});

const chatContainer = ref(null);

// Auto-scroll al último mensaje
watch(() => props.messages.length, () => {
    nextTick(() => {
        if (chatContainer.value) {
            chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
        }
    });
});

const sendMessage = () => {
    if (!form.message.trim()) return;
    form.post(route('chat.send', { id: props.conversation.id }), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
        },
    });
};

// ---------------------------
// Modal de etiquetas
// ---------------------------
const showTagModal = ref(false);
const allTags = ref([]);
const selectedTagIds = ref([]);
const newTagName = ref('');
const newTagColor = ref('#3498DB');
const showNewTagForm = ref(false);

const colorOptions = ['#FFD700', '#3498DB', '#E74C3C', '#2ECC71', '#9B59B6', '#F39C12', '#1ABC9C', '#E67E22'];

// Cargar tags al abrir el modal
async function openTagModal() {
    showTagModal.value = true;
    showNewTagForm.value = false;
    newTagName.value = '';
    newTagColor.value = '#3498DB';

    try {
        const response = await fetch('/api/tags');
        allTags.value = await response.json();
    } catch (e) {
        console.error('Error al cargar tags:', e);
    }

    selectedTagIds.value = (props.contactTags || []).map(t => t.id);
}

function closeTagModal() {
    showTagModal.value = false;
}

function toggleTag(tagId) {
    const index = selectedTagIds.value.indexOf(tagId);
    if (index > -1) {
        selectedTagIds.value.splice(index, 1);
    } else {
        selectedTagIds.value.push(tagId);
    }
}

function saveTags() {
    // Construir la URL manualmente para evitar errores de Ziggy
    const url = `/contacts/${props.conversation.contact_id}/tags`;
    
    router.post(url, { tag_ids: selectedTagIds.value },{
        onSuccess: () => {
            closeTagModal();
            router.reload();
        },
        onError: (errors) => {
            console.error('Error al guardar tags:', errors);
        },
    });
}

// Crear nuevo tag al vuelo
async function createNewTag() {
    if (!newTagName.value.trim()) return;

    try {
        const response = await fetch('/tags', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                'Accept': 'application/json',
            },
            body: JSON.stringify({
                nombre: newTagName.value,
                color_hex: newTagColor.value,
            }),
        });

        if (response.ok) {
            const tagsResponse = await fetch('/api/tags');
            allTags.value = await tagsResponse.json();
            newTagName.value = '';
            showNewTagForm.value = false;
        }
    } catch (e) {
        console.error('Error al crear tag:', e);
    }
}

// Scroll inicial al cargar
onMounted(() => {
    nextTick(() => {
        if (chatContainer.value) {
            chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
        }
    });
});
</script>

<template>
    <Head :title="conversation.contact_name" />

    <AuthenticatedLayout>
        <div class="flex flex-col h-[calc(100vh-4rem)] max-w-4xl mx-auto">
            <!-- Encabezado de la conversación -->
            <div class="bg-white border-b p-4 flex items-center justify-between">
                <div class="flex items-center space-x-3">
                    <Link :href="route('chat.index')" class="text-blue-600 hover:underline md:hidden">
                        &larr; Volver
                    </Link>
                    <h2 class="text-xl font-semibold">{{ conversation.contact_name }}</h2>
                        <div class="flex flex-wrap gap-1 mt-1 sm:mt-0">
                            <span v-for="(tag, index) in contactTags.slice(0, 3)" :key="tag.id"
                                class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium text-white truncate max-w-[100px]"
                                :style="{ backgroundColor: tag.color_hex }">
                                {{ tag.nombre }}
                            </span>
                            <span v-if="contactTags.length > 3"
                                class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-gray-200 text-gray-600">
                                +{{ contactTags.length - 3 }}
                            </span>
                        </div>
                </div>
                <!-- Botón de etiquetas -->
                <button @click="openTagModal"
                        class="bg-gray-100 hover:bg-gray-200 text-gray-700 px-3 py-2 rounded-full text-sm font-bold transition"
                        title="Gestionar etiquetas">
                    + Etiquetas
                </button>
            </div>

            <!-- Mensajes -->
            <div ref="chatContainer" class="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-100">
                <div v-for="msg in messages" :key="msg.id"
                     :class="['flex', msg.from === 'agent' ? 'justify-end' : 'justify-start']">
                    <div :class="[
                        'max-w-[70%] rounded-lg px-4 py-2 text-sm',
                        msg.from === 'agent' ? 'bg-blue-500 text-white' : 'bg-white text-gray-800 shadow'
                    ]">
                        <p>{{ msg.body }}</p>
                        <span class="text-xs opacity-70 block mt-1">{{ msg.time }}</span>
                    </div>
                </div>
            </div>

            <!-- Campo de envío -->
            <div class="bg-white border-t p-4">
                <form @submit.prevent="sendMessage" class="flex space-x-2">
                    <input v-model="form.message" type="text" placeholder="Escribe un mensaje..."
                           class="flex-1 border rounded-full px-4 py-2 focus:outline-none focus:ring focus:border-blue-300" />
                    <button type="submit" :disabled="form.processing"
                            class="bg-blue-500 text-white px-6 py-2 rounded-full hover:bg-blue-600 disabled:opacity-50">
                        Enviar
                    </button>
                </form>
            </div>
        </div>

        <!-- Modal de etiquetas -->
        <div v-if="showTagModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg p-6 w-full max-w-md max-h-[80vh] overflow-y-auto">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-semibold">Etiquetas del contacto</h3>
                    <button @click="closeTagModal" class="text-gray-500 hover:text-gray-700 text-xl">&times;</button>
                </div>

                <!-- Lista de tags existentes -->
                <div class="space-y-2 mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-2">Etiquetas disponibles:</label>
                    <div v-for="tag in allTags" :key="tag.id"
                         @click="toggleTag(tag.id)"
                         class="flex items-center space-x-3 p-2 rounded cursor-pointer hover:bg-gray-50"
                         :class="selectedTagIds.includes(tag.id) ? 'bg-blue-50' : ''">
                        <input type="checkbox"
                               :checked="selectedTagIds.includes(tag.id)"
                               class="rounded" />
                        <span class="h-3 w-3 rounded-full" :style="{ backgroundColor: tag.color_hex }"></span>
                        <span class="text-sm">{{ tag.nombre }}</span>
                    </div>
                </div>

                <!-- Crear nuevo tag -->
                <div class="border-t pt-4">
                    <button v-if="!showNewTagForm"
                            @click="showNewTagForm = true"
                            class="text-blue-600 text-sm hover:underline">
                        + Crear nueva etiqueta
                    </button>
                    <div v-else class="space-y-3">
                        <input v-model="newTagName" type="text" placeholder="Nombre de la etiqueta"
                               class="w-full border rounded px-3 py-2 text-sm" />
                        <div class="flex flex-wrap gap-2">
                            <button v-for="color in colorOptions" :key="color"
                                    type="button"
                                    @click="newTagColor = color"
                                    class="h-6 w-6 rounded-full border-2"
                                    :class="newTagColor === color ? 'border-gray-900' : 'border-gray-300'"
                                    :style="{ backgroundColor: color }">
                            </button>
                        </div>
                        <div class="flex space-x-2">
                            <button @click="createNewTag"
                                    class="bg-green-500 text-white px-3 py-1 rounded text-sm hover:bg-green-600">
                                Crear
                            </button>
                            <button @click="showNewTagForm = false"
                                    class="bg-gray-200 text-gray-700 px-3 py-1 rounded text-sm hover:bg-gray-300">
                                Cancelar
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Botones de acción -->
                <div class="flex justify-end space-x-2 mt-4 border-t pt-4">
                    <button @click="closeTagModal"
                            class="px-4 py-2 text-sm bg-gray-200 rounded hover:bg-gray-300">
                        Cancelar
                    </button>
                    <button @click="saveTags"
                            class="px-4 py-2 text-sm bg-blue-500 text-white rounded hover:bg-blue-600">
                        Guardar etiquetas
                    </button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>