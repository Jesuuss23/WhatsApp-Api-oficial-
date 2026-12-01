<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import axios from 'axios';
import { Cog, FlaskConical, History, Image as ImageIcon, Paperclip, RotateCcw, ScrollText, SendHorizontal, Settings2, UserRound } from 'lucide-vue-next';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiCheckbox, UiField, UiInput, UiTextarea } from '@/Components/ui';
import PromptTests from '@/Components/Ai/PromptTests.vue';

const props = defineProps({
    sectionTitles: Object,
    sections: Object,
    activeVersionId: Number,
    versions: Array,
    engine: Object,
    testCases: { type: Array, default: () => [] },
    latestRun: { type: Object, default: null },
    tools: { type: Array, default: () => [] },
});

const hints = {
    business: 'Qué venden, dónde atienden, horarios, datos que el cliente suele preguntar.',
    sales_flow: 'Los pasos que debe seguir la IA para llevar al cliente hasta el pedido.',
    policies: 'Lo que nunca debe prometer o hacer, y cuándo pasar a una persona.',
    faq: 'Preguntas y respuestas frecuentes (pregunta → respuesta).',
    style: 'Largo de los mensajes, uso de emojis, cómo tratar al cliente.',
};

const form = useForm({
    sections: { ...props.sections },
    note: '',
    confirm_failing: false,
});
const testRun = ref(props.latestRun);

const savedSnapshot = ref(JSON.stringify(props.sections));
const dirty = computed(() => JSON.stringify(form.sections) !== savedSnapshot.value);

function publish(confirmFailing = false) {
    form.confirm_failing = confirmFailing;
    form.post(route('ai-prompt.store'), {
        preserveScroll: true,
        onSuccess: () => {
            savedSnapshot.value = JSON.stringify(form.sections);
            form.note = '';
        },
        onError: (errors) => {
            // Las conversaciones de prueba fallan o no se corrieron: se pide confirmación.
            if (errors.tests && !confirmFailing && confirm(`${errors.tests}\n\n¿Publicar igual? La IA usará este prompt desde el próximo mensaje.`)) {
                publish(true);
            }
        },
    });
}

const previewVersion = ref(null);

function loadVersion(version) {
    if (dirty.value && !confirm('Tienes cambios sin guardar. ¿Cargar esta versión en el editor igualmente?')) return;
    form.sections = { ...version.sections };
    previewVersion.value = version.version;
}

function activate(version) {
    if (!confirm(`¿Volver a la versión ${version.version}? La IA la usará desde el próximo mensaje.`)) return;
    router.post(route('ai-prompt.activate', version.id), {}, {
        preserveScroll: true,
        onSuccess: () => {
            form.sections = { ...version.sections };
            savedSnapshot.value = JSON.stringify(version.sections);
            previewVersion.value = null;
        },
    });
}

// ---------------------------------------------------------------------
// Simulador
// ---------------------------------------------------------------------

const chat = ref([]);
const draftText = ref('');
const sendImage = ref(false);
const useDraft = ref(true);
const customerName = ref('Cliente de prueba');
const simulating = ref(false);
const simError = ref(null);
const lastTurn = ref(null);
const chatBox = ref(null);

async function simulate() {
    const text = draftText.value.trim() || (sendImage.value ? '[Envía la foto del comprobante]' : '');
    if (!text || simulating.value) return;

    chat.value.push({ role: 'user', content: text, image: sendImage.value });
    draftText.value = '';
    simError.value = null;
    simulating.value = true;
    scrollChat();

    try {
        const { data } = await axios.post(route('ai-prompt.simulate'), {
            messages: chat.value.filter(m => m.role !== 'note').map(m => ({ role: m.role, content: m.content })),
            customer_name: customerName.value,
            has_image: sendImage.value,
            sections: useDraft.value ? form.sections : null,
        });

        lastTurn.value = data;
        if (data.reply) chat.value.push({ role: 'assistant', content: data.reply });
        (data.attachments || []).forEach(label => chat.value.push({ role: 'note', kind: 'file', content: label }));
        (data.events || []).forEach(event => chat.value.push({ role: 'note', kind: 'event', content: event }));
        if (data.handed_off) chat.value.push({ role: 'note', kind: 'handoff', content: 'La conversación pasaría a un asesor.' });
    } catch (e) {
        simError.value = e.response?.data?.error || e.response?.data?.message || 'No se pudo simular.';
        chat.value.pop();
        draftText.value = text;
    } finally {
        simulating.value = false;
        sendImage.value = false;
        scrollChat();
    }
}

function resetChat() {
    chat.value = [];
    lastTurn.value = null;
    simError.value = null;
}

function scrollChat() {
    nextTick(() => chatBox.value && (chatBox.value.scrollTop = chatBox.value.scrollHeight));
}

const noteIcon = { file: Paperclip, event: Cog, handoff: UserRound };
</script>

<template>
    <AuthenticatedLayout title="Prompt y simulador">
        <PageHeader title="Prompt y simulador" :description="`Motor: ${engine.provider} · ${engine.model}`">
            <template #meta><UiBadge v-if="!engine.active" tone="danger" dot class="mt-2">IA apagada</UiBadge></template>
            <UiButton :icon="Settings2" :href="route('ai-settings.index')">Motor y datos</UiButton>
            <UiButton :icon="ScrollText" :href="route('ai-turns.index')">Registro</UiButton>
        </PageHeader>

        <div class="grid gap-4 xl:grid-cols-5">
            <div class="space-y-4 xl:col-span-3">
                <UiCard title="Instrucciones del negocio">
                    <template #actions>
                        <UiBadge v-if="previewVersion" tone="warning">Editando desde la versión {{ previewVersion }}</UiBadge>
                        <UiBadge v-else-if="dirty" tone="warning" dot>Cambios sin guardar</UiBadge>
                    </template>

                    <div class="space-y-4">
                        <UiField v-for="(title, key) in sectionTitles" :key="key" :label="title" :hint="hints[key]" :error="form.errors[`sections.${key}`]">
                            <UiTextarea v-model="form.sections[key]" rows="5" class="text-sm" />
                        </UiField>

                        <UiAlert v-if="form.errors.tests" tone="warning">{{ form.errors.tests }}</UiAlert>
                        <UiAlert tone="info" title="Reglas del sistema">
                            La IA siempre las sigue: precios, delivery y pagos salen solo del catálogo; el total del pedido lo calcula el sistema; nunca confirma pagos; un “ya pagué” sin foto no es comprobante.
                        </UiAlert>
                    </div>

                    <template #footer>
                        <div class="flex w-full flex-col gap-2 sm:flex-row">
                            <UiInput v-model="form.note" maxlength="200" placeholder="Nota de la versión (opcional): qué cambiaste" class="flex-1" />
                            <UiButton variant="primary" :loading="form.processing" @click="publish()">Guardar y usar esta versión</UiButton>
                        </div>
                    </template>
                </UiCard>

                <PromptTests :cases="testCases" :latest-run="latestRun" :tools="tools" :sections="form.sections" @run-finished="testRun = $event" />

                <UiCard title="Historial de versiones" flush>
                    <template #actions><History class="h-4 w-4 text-fg-subtle" /></template>
                    <p v-if="!versions.length" class="px-5 py-4 text-sm text-fg-subtle">Aún no hay versiones guardadas: la IA usa el texto de ejemplo de arriba.</p>
                    <ul class="divide-y divide-line">
                        <li v-for="v in versions" :key="v.id" class="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                            <div class="min-w-0">
                                <p class="flex items-center gap-2 font-medium text-fg">
                                    Versión {{ v.version }}
                                    <UiBadge v-if="v.id === activeVersionId" tone="success" size="xs">En uso</UiBadge>
                                    <UiBadge v-if="v.tests" :tone="v.tests.failed ? 'danger' : 'success'" size="xs" :title="'Conversaciones de prueba al publicar'">
                                        <FlaskConical class="mr-0.5 h-3 w-3" />{{ v.tests.passed }}/{{ v.tests.passed + v.tests.failed }}
                                    </UiBadge>
                                </p>
                                <p class="truncate text-xs text-fg-subtle">{{ v.created_at }} · {{ v.author || 'Sistema' }}<span v-if="v.note"> · {{ v.note }}</span></p>
                            </div>
                            <div class="flex shrink-0 gap-1">
                                <UiButton size="xs" variant="ghost" @click="loadVersion(v)">Ver</UiButton>
                                <UiButton v-if="v.id !== activeVersionId" size="xs" variant="soft" @click="activate(v)">Volver a esta</UiButton>
                            </div>
                        </li>
                    </ul>
                </UiCard>
            </div>

            <div class="xl:col-span-2">
                <section class="flex h-[78vh] flex-col overflow-hidden rounded-xl border border-line bg-surface shadow-card xl:sticky xl:top-4">
                    <div class="flex items-center justify-between gap-2 border-b border-line px-4 py-3">
                        <div>
                            <h2 class="text-sm font-semibold text-fg">Simulador</h2>
                            <p class="text-xs text-fg-subtle">No envía nada por WhatsApp ni crea pedidos reales.</p>
                        </div>
                        <UiButton size="xs" variant="ghost" :icon="RotateCcw" @click="resetChat">Reiniciar</UiButton>
                    </div>

                    <div class="flex flex-wrap items-center gap-3 border-b border-line px-4 py-2">
                        <UiCheckbox v-model="useDraft" label="Probar el texto del editor (sin guardar)" class="text-xs" />
                        <UiInput v-model="customerName" size="sm" placeholder="Nombre del cliente" class="w-40" aria-label="Nombre del cliente" />
                    </div>

                    <div ref="chatBox" class="flex-1 space-y-2 overflow-y-auto bg-bubble-chat p-4">
                        <p v-if="!chat.length" class="mt-8 text-center text-xs text-fg-subtle">Escribe como si fueras un cliente.</p>
                        <div v-for="(m, i) in chat" :key="i" :class="['flex', m.role === 'user' ? 'justify-end' : m.role === 'assistant' ? 'justify-start' : 'justify-center']">
                            <div v-if="m.role === 'note'" class="inline-flex items-center gap-1 rounded-md bg-surface/80 px-2 py-1 text-2xs text-fg-muted">
                                <component :is="noteIcon[m.kind] || Cog" class="h-3 w-3" />{{ m.content }}
                            </div>
                            <div v-else :class="['max-w-[85%] whitespace-pre-wrap rounded-xl px-3 py-2 text-sm text-fg shadow-sm', m.role === 'user' ? 'bg-bubble-out' : 'bg-bubble-in']">
                                <span v-if="m.image" class="mb-0.5 flex items-center gap-1 text-2xs text-fg-subtle"><ImageIcon class="h-3 w-3" /> con imagen</span>{{ m.content }}
                            </div>
                        </div>
                        <div v-if="simulating" class="flex justify-start"><div class="rounded-xl bg-bubble-in px-3 py-2 text-sm text-fg-subtle">escribiendo…</div></div>
                    </div>

                    <div v-if="simError" class="bg-danger-soft px-4 py-2 text-xs text-danger">{{ simError }}</div>
                    <div v-if="lastTurn" class="border-t border-line px-4 py-1.5 text-2xs tabular-nums text-fg-subtle">
                        {{ lastTurn.tokens.input + lastTurn.tokens.output }} tokens · US$ {{ Number(lastTurn.cost).toFixed(5) }} · {{ (lastTurn.duration_ms / 1000).toFixed(1) }} s
                        <span v-if="lastTurn.tools?.length"> · herramientas: {{ lastTurn.tools.map(t => t.name).join(', ') }}</span>
                    </div>

                    <form class="flex items-center gap-2 border-t border-line p-3" @submit.prevent="simulate">
                        <button
                            type="button"
                            :aria-pressed="sendImage"
                            title="Simula que el cliente envía una foto (por ejemplo, un comprobante)"
                            :class="['inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border', sendImage ? 'border-primary bg-primary-soft text-primary' : 'border-line text-fg-muted hover:bg-subtle']"
                            @click="sendImage = !sendImage"
                        ><ImageIcon class="h-4 w-4" /></button>
                        <UiInput v-model="draftText" maxlength="4000" placeholder="Mensaje del cliente…" class="flex-1" aria-label="Mensaje del cliente" />
                        <UiButton type="submit" variant="primary" icon-only :icon="SendHorizontal" :loading="simulating" aria-label="Enviar" />
                    </form>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
