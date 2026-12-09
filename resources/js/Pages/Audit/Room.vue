<script setup>
import { nextTick, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiCard } from '@/Components/ui';
import VoiceRoom from '@/Components/Audit/VoiceRoom.vue';
import { money } from '@/lib/format';

/** Sala de una auditoría vista por un operador invitado: voz, sus propios números y las respuestas del asistente. */
const props = defineProps({
    audit: { type: Object, required: true },
    me: { type: Object, default: null },
    answers: { type: Array, default: () => [] },
    voice: { type: Object, default: () => ({ configured: false }) },
});

const list = ref([...props.answers]);
const scroller = ref(null);
const closed = ref(props.audit.status !== 'open');
const mins = (s) => (s === null || s === undefined ? '—' : s < 60 ? `${s} s` : `${Math.round(s / 60)} min`);
const format = (t) => String(t ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');

function onAnswer(item) {
    if (list.value.some((a) => a.id === item.id)) return;
    list.value.push(item);
    nextTick(() => scroller.value && (scroller.value.scrollTop = scroller.value.scrollHeight));
}
function onClosed() {
    closed.value = true;
    router.reload({ only: ['audit'] });
}
</script>

<template>
    <AuthenticatedLayout :title="audit.title">
        <PageHeader :title="audit.title" :description="`Periodo revisado: ${audit.period_from} al ${audit.period_to}. Dirige ${audit.creator || 'tu supervisor'}.`" />

        <UiAlert v-if="closed" tone="info" class="mb-4">Esta auditoría ya terminó. Tus compromisos están en «Mis compromisos».</UiAlert>

        <div class="grid gap-4 xl:grid-cols-[1fr_22rem]">
            <div class="space-y-4">
                <VoiceRoom v-if="!closed" :audit-id="audit.id" :configured="voice.configured" @answer="onAnswer" @closed="onClosed" />

                <UiCard title="Respuestas del asistente" :padded="false">
                    <div ref="scroller" class="max-h-[50vh] space-y-4 overflow-y-auto px-4 py-4">
                        <p v-if="!list.length" class="text-sm text-fg-subtle">Aquí aparecen las preguntas que hace el supervisor y lo que responde el asistente.</p>
                        <div v-for="a in list" :key="a.id" class="space-y-1.5">
                            <p class="text-xs text-fg-subtle">{{ a.asked_by || 'Supervisor' }} preguntó:</p>
                            <p class="w-fit max-w-[90%] rounded-2xl bg-subtle px-3 py-2 text-sm text-fg">{{ a.question }}</p>
                            <p class="w-fit max-w-[95%] whitespace-pre-line rounded-2xl border border-line px-3 py-2 text-sm text-fg" v-html="format(a.answer)" />
                        </div>
                    </div>
                </UiCard>
            </div>

            <UiCard title="Tus números del periodo">
                <p v-if="!me" class="text-sm text-fg-subtle">Sin métricas en el periodo.</p>
                <dl v-else class="grid grid-cols-2 gap-3 text-sm">
                    <div><dt class="text-xs text-fg-subtle">Chats atendidos</dt><dd class="font-semibold tabular-nums text-fg">{{ me.chats_attended }}</dd></div>
                    <div><dt class="text-xs text-fg-subtle">1.ª respuesta</dt><dd class="font-semibold tabular-nums text-fg">{{ mins(me.first_response_avg) }}</dd></div>
                    <div><dt class="text-xs text-fg-subtle">Sin responder</dt><dd class="font-semibold tabular-nums" :class="me.unanswered_chats ? 'text-danger' : 'text-fg'">{{ me.unanswered_chats }}</dd></div>
                    <div><dt class="text-xs text-fg-subtle">Pedidos cerrados</dt><dd class="font-semibold tabular-nums text-fg">{{ me.orders_closed }}</dd></div>
                    <div><dt class="text-xs text-fg-subtle">Ventas</dt><dd class="font-semibold tabular-nums text-fg">{{ money(me.sales_amount, 0) }}</dd></div>
                    <div><dt class="text-xs text-fg-subtle">Clientes molestos</dt><dd class="font-semibold tabular-nums" :class="me.negative ? 'text-danger' : 'text-fg'">{{ me.negative }}</dd></div>
                </dl>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
