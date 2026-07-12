<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, Link, router } from '@inertiajs/vue3';
import { ref, watch, nextTick, onMounted } from 'vue';
import LinkPreview from '@/Components/LinkPreview.vue';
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
// Función para parsear el mensaje y detectar URLs
function parseMessage(text) {
    if (!text) return [];
    
    // Regex mejorada que captura URLs completas incluyendo parámetros
    const urlRegex = /https?:\/\/[^\s<>"']+/g;
    const parts = [];
    let lastIndex = 0;
    let match;

    while ((match = urlRegex.exec(text)) !== null) {
        if (match.index > lastIndex) {
            parts.push({ text: text.substring(lastIndex, match.index), isUrl: false });
        }
        parts.push({ text: match[0], isUrl: true });
        lastIndex = match.index + match[0].length;
    }

    if (lastIndex < text.length) {
        parts.push({ text: text.substring(lastIndex), isUrl: false });
    }

    return parts.length > 0 ? parts : [{ text, isUrl: false }];
}

// Verificar si una URL debería mostrar vista previa
function isPreviewable(url) {
    const nonPreviewable = ['.jpg', '.jpeg', '.png', '.gif', '.webp', '.mp4', '.mp3', '.pdf', '.zip'];
    return !nonPreviewable.some(ext => url.toLowerCase().endsWith(ext));
}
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
                    
                    <!-- Burbuja del mensaje -->
                    <div :class="[
                        'max-w-[70%] rounded-lg px-4 py-2 text-sm',
                        msg.from === 'agent' ? 'bg-blue-500 text-white' : 'bg-white text-gray-800 shadow'
                    ]">
                        
                        <!-- Texto con links detectados -->
                        <p v-if="msg.body" class="whitespace-pre-wrap break-words">
                            <template v-for="(part, i) in parseMessage(msg.body)" :key="i">
                                <a v-if="part.isUrl"
                                :href="part.text"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="underline"
                                :class="msg.from === 'agent' ? 'text-white' : 'text-blue-600'">
                                    {{ part.text }}
                                </a>
                                <span v-else>{{ part.text }}</span>
                            </template>
                        </p>

                        <!-- Vista previa de URLs (Open Graph) -->
                        <div v-for="(url, i) in msg.urls" :key="'url-'+i" class="mt-2">
                            <LinkPreview v-if="isPreviewable(url)" :url="url" :is-agent="msg.from === 'agent'" />
                            <a v-else :href="url" target="_blank" rel="noopener noreferrer"
                            class="text-xs underline block mt-1"
                            :class="msg.from === 'agent' ? 'text-white' : 'text-blue-600'">
                                {{ url }}
                            </a>
                        </div>

                        <!-- Audio -->
                        <div v-if="msg.tipo === 'audio' && msg.attachment?.url" class="mt-1">
                            <audio controls class="max-w-full h-8">
                                <source :src="msg.attachment.url" :type="msg.attachment.mime_type">
                                Tu navegador no soporta audio.
                            </audio>
                        </div>
                        <div v-else-if="msg.tipo === 'audio' && !msg.attachment?.url" class="flex items-center space-x-2 text-gray-500">
                            <span>🎤</span>
                            <span class="text-xs">Mensaje de voz (descargando...)</span>
                        </div>

                        <!-- Imagen -->
                        <div v-if="msg.tipo === 'image' && msg.attachment?.url" class="mt-1">
                            <a :href="msg.attachment.url" target="_blank">
                                <img :src="msg.attachment.url" alt="Imagen" class="max-w-full rounded max-h-60 object-cover cursor-pointer" />
                            </a>
                        </div>
                        <div v-else-if="msg.tipo === 'image' && !msg.attachment?.url" class="flex items-center space-x-2 text-gray-500">
                            <span>🖼️</span>
                            <span class="text-xs">Imagen (descargando...)</span>
                        </div>

                        <!-- Video -->
                        <div v-if="msg.tipo === 'video' && msg.attachment?.url" class="mt-1">
                            <video controls class="max-w-full rounded max-h-60">
                                <source :src="msg.attachment.url" :type="msg.attachment.mime_type">
                                Tu navegador no soporta video.
                            </video>
                        </div>
                        <div v-else-if="msg.tipo === 'video' && !msg.attachment?.url" class="flex items-center space-x-2 text-gray-500">
                            <span>🎬</span>
                            <span class="text-xs">Video (descargando...)</span>
                        </div>

                        <!-- Documento -->
                        <div v-if="msg.tipo === 'document' && msg.attachment?.url" class="mt-1">
                            <a :href="msg.attachment.url" target="_blank"
                            class="flex items-center space-x-2 underline"
                            :class="msg.from === 'agent' ? 'text-white' : 'text-blue-600'">
                                <span>📄</span>
                                <span class="text-xs">Descargar documento</span>
                            </a>
                        </div>
                        <div v-else-if="msg.tipo === 'document' && !msg.attachment?.url" class="flex items-center space-x-2 text-gray-500">
                            <span>📄</span>
                            <span class="text-xs">Documento (descargando...)</span>
                        </div>

                        <!-- Sticker -->
                        <div v-if="msg.tipo === 'sticker' && msg.attachment?.url" class="mt-1">
                            <img :src="msg.attachment.url" alt="Sticker" class="max-w-[120px] max-h-[120px]" />
                        </div>
                        <div v-else-if="msg.tipo === 'sticker' && !msg.attachment?.url" class="flex items-center space-x-2 text-gray-500">
                            <span>🌟</span>
                            <span class="text-xs">Sticker (descargando...)</span>
                        </div>

                        <!-- Ubicación -->
                        <div v-if="msg.tipo === 'location' && msg.location" class="mt-2">
                            <!-- Miniatura del mapa -->
                            <a :href="`https://www.google.com/maps?q=${msg.location.latitud},${msg.location.longitud}`"
                            target="_blank"
                            class="block">
                                <img :src="`https://staticmap.openstreetmap.de/staticmap.php?center=${msg.location.latitud},${msg.location.longitud}&zoom=16&size=300x150&markers=${msg.location.latitud},${msg.location.longitud},red-pushpin`"
                                    alt="Mapa de ubicación"
                                    class="w-full max-w-[300px] rounded border border-gray-300 hover:opacity-90 transition"
                                    loading="lazy" />
                            </a>
                            <!-- Nombre y dirección -->
                            <div class="mt-1">
                                <p v-if="msg.location.nombre_lugar" class="text-xs font-semibold">
                                    📍 {{ msg.location.nombre_lugar }}
                                </p>
                                <p v-if="msg.location.direccion_lugar" class="text-xs opacity-70">
                                    {{ msg.location.direccion_lugar }}
                                </p>
                            </div>
                            <!-- Enlace a Google Maps -->
                            <a :href="`https://www.google.com/maps?q=${msg.location.latitud},${msg.location.longitud}`"
                            target="_blank"
                            class="text-xs underline mt-1 inline-block"
                            :class="msg.from === 'agent' ? 'text-white' : 'text-blue-600'">
                                Abrir en Google Maps ↗
                            </a>
                        </div>

                        <!-- Contacto compartido -->
                        <div v-if="msg.tipo === 'contacts'" class="flex items-center space-x-2 mt-1">
                            <span>👤</span>
                            <span class="text-xs">{{ msg.body }}</span>
                        </div>

                        <!-- Hora -->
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