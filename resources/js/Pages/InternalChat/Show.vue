<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { ChevronLeft, Paperclip, SendHorizontal, X } from 'lucide-vue-next';
import echo from '@/echo';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { UiAvatar, UiButton } from '@/Components/ui';

const props = defineProps({ conversation: Object, messages: Array });
const page = usePage();
const me = page.props.auth.user.id;

const list = ref([...props.messages]);
const text = ref('');
const file = ref(null);
const sending = ref(false);
const scroller = ref(null);

const scrollDown = () => nextTick(() => scroller.value && (scroller.value.scrollTop = scroller.value.scrollHeight));

async function send() {
    if (!text.value.trim() && !file.value) return;
    sending.value = true;
    const data = new FormData();
    data.append('message', text.value || '');
    if (file.value) data.append('attachment', file.value);
    try {
        await axios.post(route('internal.messages.store', { conversation: props.conversation.id }), data);
        text.value = '';
        file.value = null;
    } catch (e) {
        alert(e.response?.data?.message || 'No se pudo enviar el mensaje.');
    } finally {
        sending.value = false;
    }
}

const channel = 'internal-conversation.' + props.conversation.id;
onMounted(() => {
    scrollDown();
    try {
        echo.private(channel).listen('.message.sent', (data) => {
            if (!list.value.some((m) => m.id === data.id)) list.value.push(data);
            scrollDown();
        });
    } catch {
        /* sin tiempo real */
    }
});
onBeforeUnmount(() => {
    try {
        echo.leave(channel);
    } catch {
        /* nada */
    }
});
</script>

<template>
    <AuthenticatedLayout :title="conversation.title" full-bleed hide-mobile-tabs>
        <div class="mx-auto flex min-h-0 w-full max-w-4xl flex-1 flex-col border-line bg-bubble-chat md:border-x">
            <header class="flex h-14 shrink-0 items-center gap-3 border-b border-line bg-surface px-3">
                <UiButton :href="route('internal-chat.index')" variant="ghost" size="sm" icon-only :icon="ChevronLeft" aria-label="Volver" />
                <UiAvatar :name="conversation.title" size="sm" />
                <div class="min-w-0">
                    <p class="truncate text-sm font-semibold text-fg">{{ conversation.title }}</p>
                    <p class="truncate text-2xs text-fg-subtle">{{ conversation.participants }}</p>
                </div>
            </header>

            <div ref="scroller" class="min-h-0 flex-1 space-y-2 overflow-y-auto p-4">
                <div v-for="msg in list" :key="msg.id" :class="['lazy-row flex', msg.sender_id === me ? 'justify-end' : 'justify-start']">
                    <div :class="['max-w-[80%] rounded-2xl px-3 py-2 text-sm shadow-sm', msg.sender_id === me ? 'rounded-br-md bg-bubble-out' : 'rounded-bl-md bg-bubble-in']">
                        <p v-if="msg.sender_id !== me" class="mb-0.5 text-xs font-semibold text-primary">{{ msg.sender_name }}</p>
                        <p v-if="msg.body" class="whitespace-pre-wrap break-words text-fg">{{ msg.body }}</p>
                        <img v-if="msg.mime_type?.startsWith('image/')" :src="msg.attachment_url" alt="" class="mt-1 max-h-60 rounded-lg object-cover" loading="lazy" />
                        <video v-else-if="msg.mime_type?.startsWith('video/')" controls class="mt-1 max-h-60 rounded-lg"><source :src="msg.attachment_url" :type="msg.mime_type" /></video>
                        <audio v-else-if="msg.mime_type?.startsWith('audio/')" controls class="mt-1"><source :src="msg.attachment_url" :type="msg.mime_type" /></audio>
                        <a v-else-if="msg.attachment_url" :href="msg.attachment_url" target="_blank" rel="noopener" class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-info underline"><Paperclip class="h-3 w-3" />Archivo</a>
                        <span class="mt-0.5 block text-right text-2xs text-fg-subtle">{{ msg.time }}</span>
                    </div>
                </div>
            </div>

            <form class="safe-bottom shrink-0 border-t border-line bg-surface p-3" @submit.prevent="send">
                <div v-if="file" class="mb-2 flex items-center gap-2 rounded-lg bg-subtle px-3 py-1.5 text-xs text-fg-muted">
                    <Paperclip class="h-3.5 w-3.5" /><span class="flex-1 truncate">{{ file.name }}</span>
                    <button type="button" aria-label="Quitar archivo" @click="file = null"><X class="h-3.5 w-3.5" /></button>
                </div>
                <div class="flex items-center gap-2">
                    <label class="inline-flex h-9 w-9 cursor-pointer items-center justify-center rounded-lg text-fg-muted hover:bg-subtle" aria-label="Adjuntar">
                        <Paperclip class="h-4 w-4" />
                        <input type="file" class="sr-only" accept="image/*,video/*,audio/*,.pdf,.doc,.docx" @change="file = $event.target.files[0]" />
                    </label>
                    <input v-model="text" class="ui-input flex-1" placeholder="Escribe un mensaje…" aria-label="Mensaje" />
                    <UiButton type="submit" variant="primary" icon-only :icon="SendHorizontal" :loading="sending" aria-label="Enviar" />
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
