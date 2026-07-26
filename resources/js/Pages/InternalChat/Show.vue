<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { ref, nextTick, onMounted } from 'vue';
import echo from '@/echo';

const props = defineProps({
    conversation: Object,
    messages: Array,
});

const messageText = ref('');
const file = ref(null);
const sending = ref(false);
const chatContainer = ref(null);

const handleFileUpload = (e) => {
    file.value = e.target.files[0];
};

const sendMessage = async () => {
    if (!messageText.value.trim() && !file.value) return;
    sending.value = true;

    const data = new FormData();
    data.append('message', messageText.value || '');
    if (file.value) data.append('attachment', file.value);

    try {
        const res = await fetch(route('internal.messages.store', { conversation: props.conversation.id }), {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            },
            body: data,
        });
        if (res.ok) {
            messageText.value = '';
            file.value = null;
            // El mensaje aparecerá por el evento de Soketi
        } else {
            console.error('Error al enviar:', res.status, await res.text());
        }
    } catch (e) {
        console.error(e);
    } finally {
        sending.value = false;
    }
};

onMounted(() => {
    nextTick(() => {
        if (chatContainer.value) {
            chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
        }
    });

    echo.channel('internal-conversation.' + props.conversation.id)
        .listen('.message.sent', (data) => {
            props.messages.push(data);
            nextTick(() => {
                if (chatContainer.value) {
                    chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
                }
            });
        });
});
</script>

<template>
    <Head :title="conversation.title" />
    <AuthenticatedLayout>
        <div class="flex flex-col h-[calc(100vh-4rem)] max-w-4xl mx-auto">
            <!-- Encabezado -->
            <div class="bg-white border-b p-4 flex items-center">
                <Link :href="route('internal-chat.index')" class="text-blue-600 hover:underline md:hidden">&larr;</Link>
                <h2 class="text-xl font-semibold ml-2">{{ conversation.title }}</h2>
                <span class="text-sm text-gray-500 ml-2">{{ conversation.participants }}</span>
            </div>

            <!-- Mensajes -->
            <div ref="chatContainer" class="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-100">
                <div v-for="msg in messages" :key="msg.id"
                     :class="['flex', msg.sender_id === $page.props.auth.user.id ? 'justify-end' : 'justify-start']">
                    <div :class="['max-w-[70%] rounded-lg px-4 py-2 text-sm',
                                msg.sender_id === $page.props.auth.user.id ? 'bg-blue-500 text-white' : 'bg-white text-gray-800 shadow']">
                        <p class="text-xs font-semibold mb-1">{{ msg.sender_name }}</p>
                        <p v-if="msg.body">{{ msg.body }}</p>

                        <!-- Archivos -->
                        <img v-if="msg.mime_type?.startsWith('image/')" :src="msg.attachment_url" class="max-w-full rounded mt-1 max-h-60 object-cover" />
                        <video v-else-if="msg.mime_type?.startsWith('video/')" controls class="max-w-full rounded mt-1 max-h-60">
                            <source :src="msg.attachment_url" :type="msg.mime_type" />
                        </video>
                        <audio v-else-if="msg.mime_type?.startsWith('audio/')" controls class="mt-1">
                            <source :src="msg.attachment_url" :type="msg.mime_type" />
                        </audio>
                        <a v-else-if="msg.attachment_url" :href="msg.attachment_url" target="_blank" class="text-blue-600 underline text-xs mt-1 block">
                            📎 Archivo
                        </a>

                        <span class="text-xs opacity-70 block mt-1">{{ msg.time }}</span>
                    </div>
                </div>
            </div>

            <!-- Barra de envío -->
            <div class="bg-white border-t p-4">
                <form @submit.prevent="sendMessage" class="flex items-center space-x-2">
                    <label class="cursor-pointer text-gray-500 hover:text-gray-700 text-xl p-1">
                        📎
                        <input type="file" @change="handleFileUpload" class="hidden" accept="image/*,video/*,audio/*,.pdf,.doc,.docx" />
                    </label>
                    <input v-model="messageText" type="text" placeholder="Escribe un mensaje..."
                           class="flex-1 border rounded-full px-4 py-2 focus:outline-none focus:ring focus:border-blue-300 text-sm" />
                    <button type="submit" :disabled="sending" class="bg-blue-500 text-white px-6 py-2 rounded-full hover:bg-blue-600 text-sm">
                        Enviar
                    </button>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>