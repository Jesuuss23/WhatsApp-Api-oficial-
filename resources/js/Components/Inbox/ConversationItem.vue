<script setup>
import { computed } from 'vue';
import { ArrowLeftRight, Bot, Instagram, MessageCircle, Phone, Smartphone, UserRound, UsersRound } from 'lucide-vue-next';
import { useLines } from '@/lib/lines';
import UiAvatar from '@/Components/ui/UiAvatar.vue';
import MessageStatus from '@/Components/Chat/MessageStatus.vue';
import { chatTime } from '@/lib/format';
import { draftPreview } from '@/lib/drafts';

const props = defineProps({
    conv: { type: Object, required: true },
    active: { type: Boolean, default: false },
});
const { multi, lineName, personal } = useLines();
// Con números personales también se dice por cuál línea oficial va cada chat.
const showLine = computed(() => multi.value || personal.value.length > 0);
const unread = computed(() => (props.active ? 0 : props.conv.unread_count));
// Lo que quedó escrito sin enviar en este chat.
const draft = computed(() => (props.active ? '' : draftPreview(props.conv.id)));
</script>

<template>
    <button
        type="button"
        :class="[
            'group flex w-full gap-3 border-l-2 px-3 py-3 text-left transition-colors',
            active ? 'border-primary bg-primary-soft/60' : 'border-transparent hover:bg-subtle',
        ]"
        :aria-current="active ? 'true' : undefined"
    >
        <UiAvatar :name="conv.contact_name" :status="conv.estado === 'bot' ? null : 'online'" />
        <span class="min-w-0 flex-1">
            <span class="flex items-baseline gap-2">
                <span :class="['flex-1 truncate text-sm', unread ? 'font-semibold text-fg' : 'font-medium text-fg']">{{ conv.contact_name }}</span>
                <span :class="['shrink-0 text-2xs tabular-nums', unread ? 'font-semibold text-primary' : 'text-fg-subtle']">{{ chatTime(conv.last_at) }}</span>
            </span>
            <span class="mt-0.5 flex items-center gap-1.5">
                <MessageStatus v-if="!draft && conv.last_from === 'agent' && conv.last_status" :status="conv.last_status" class="shrink-0 text-fg-subtle" />
                <span v-if="draft" class="flex-1 truncate text-xs text-fg-subtle"><span class="font-medium text-danger">Borrador: </span>{{ draft }}</span>
                <span v-else :class="['flex-1 truncate text-xs', unread ? 'text-fg' : 'text-fg-subtle']">
                    <span v-if="conv.last_from === 'agent'" class="text-fg-subtle">Tú: </span>{{ conv.last_message || 'Sin mensajes aún' }}
                </span>
                <span v-if="unread" class="flex h-5 min-w-[1.25rem] shrink-0 items-center justify-center rounded-full bg-primary px-1.5 text-2xs font-semibold text-primary-fg tabular-nums">
                    {{ unread > 99 ? '99+' : unread }}
                </span>
            </span>
            <span class="mt-1.5 flex items-center gap-1.5 overflow-hidden">
                <span
                    :class="['inline-flex shrink-0 items-center gap-1 rounded px-1.5 text-2xs font-medium', conv.estado === 'bot' ? 'bg-accent-soft text-accent' : 'bg-subtle text-fg-muted']"
                    :title="conv.estado === 'bot' ? 'Atiende la IA' : 'Atiende un asesor'"
                >
                    <component :is="conv.estado === 'bot' ? Bot : UserRound" class="h-3 w-3" />
                    {{ conv.estado === 'bot' ? 'IA' : conv.asignado_a || 'Sin asignar' }}
                </span>
                <span v-if="conv.channel === 'instagram'" class="inline-flex shrink-0 items-center gap-1 rounded bg-accent-soft px-1.5 text-2xs font-medium text-accent" title="Chat de Instagram">
                    <Instagram class="h-3 w-3" /> Instagram
                </span>
                <span v-else-if="conv.channel === 'group'" class="inline-flex shrink-0 items-center gap-1 rounded bg-success-soft px-1.5 text-2xs font-medium text-success" title="Grupo de WhatsApp">
                    <UsersRound class="h-3 w-3" /> Grupo
                </span>
                <span v-else-if="conv.channel === 'messenger'" class="inline-flex shrink-0 items-center gap-1 rounded bg-info-soft px-1.5 text-2xs font-medium text-info" title="Chat de Messenger">
                    <MessageCircle class="h-3 w-3" /> Messenger
                </span>
                <span v-else-if="conv.personal_line_id" class="inline-flex max-w-[7rem] shrink-0 items-center gap-1 truncate rounded bg-warning-soft px-1.5 text-2xs font-medium text-warning" title="Número personal (WhatsApp por QR)">
                    <Smartphone class="h-3 w-3 shrink-0" /><span class="truncate">{{ conv.personal_line || 'Personal' }}</span>
                </span>
                <span v-else-if="showLine" class="inline-flex max-w-[7rem] shrink-0 items-center gap-1 truncate rounded bg-info-soft px-1.5 text-2xs font-medium text-info" title="Número de WhatsApp del chat">
                    <Phone class="h-3 w-3 shrink-0" /><span class="truncate">{{ lineName(conv.line_id) }}</span>
                </span>
                <span v-if="conv.other_lines" class="inline-flex shrink-0 items-center gap-0.5 rounded bg-subtle px-1 text-2xs font-medium text-fg-muted" :title="`También tiene historial con ${conv.other_lines} número(s) más`">
                    <ArrowLeftRight class="h-3 w-3" aria-hidden="true" />{{ conv.other_lines + 1 }}
                </span>
                <span
                    v-for="tag in conv.tags.slice(0, 2)"
                    :key="tag.id"
                    class="inline-flex max-w-[6.5rem] items-center gap-1 truncate rounded px-1.5 text-2xs text-fg-muted"
                    :style="{ backgroundColor: tag.color_hex + '22' }"
                >
                    <span class="h-1.5 w-1.5 shrink-0 rounded-full" :style="{ backgroundColor: tag.color_hex }" />
                    <span class="truncate">{{ tag.nombre }}</span>
                </span>
                <span v-if="conv.tags.length > 2" class="text-2xs text-fg-subtle">+{{ conv.tags.length - 2 }}</span>
            </span>
        </span>
    </button>
</template>
