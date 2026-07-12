<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, Link } from '@inertiajs/vue3';
import { ref, watch, nextTick } from 'vue';

const props = defineProps({
    conversation: Object,
    messages: Array,
});

const form = useForm({
    message: '',
});

const chatContainer = ref(null);

// Auto-scroll al último mensaje cuando llega uno nuevo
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
</script>

<template>
    <Head :title="conversation.contact_name" />

    <AuthenticatedLayout>
        <div class="flex flex-col h-[calc(100vh-4rem)] max-w-4xl mx-auto">
            <!-- Encabezado de la conversación -->
            <div class="bg-white border-b p-4 flex items-center">
                <Link :href="route('chat.index')" class="text-blue-600 hover:underline mr-4 md:hidden">
                    &larr; Volver
                </Link>
                <h2 class="text-xl font-semibold">{{ conversation.contact_name }}</h2>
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
    </AuthenticatedLayout>
</template>