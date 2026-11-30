<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import axios from 'axios';

const props = defineProps({
    sectionTitles: Object,
    sections: Object,
    activeVersionId: Number,
    versions: Array,
    engine: Object,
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
});

const savedSnapshot = ref(JSON.stringify(props.sections));
const dirty = computed(() => JSON.stringify(form.sections) !== savedSnapshot.value);

function publish() {
    form.post(route('ai-prompt.store'), {
        preserveScroll: true,
        onSuccess: () => {
            savedSnapshot.value = JSON.stringify(form.sections);
            form.note = '';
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
        (data.attachments || []).forEach(label => chat.value.push({ role: 'note', content: '📎 ' + label }));
        (data.events || []).forEach(event => chat.value.push({ role: 'note', content: '⚙️ ' + event }));
        if (data.handed_off) chat.value.push({ role: 'note', content: '🙋 La conversación pasaría a un asesor.' });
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
</script>

<template>
    <Head title="Prompt y simulador" />
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-7xl mx-auto space-y-5 min-h-screen">
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">🧠 Prompt y simulador</h1>
                    <p class="text-xs text-gray-500 mt-0.5">
                        Motor: {{ engine.provider }} · {{ engine.model }}
                        <span v-if="!engine.active" class="text-red-600 font-bold">· IA apagada</span>
                    </p>
                </div>
                <div class="flex gap-2 text-xs">
                    <Link :href="route('ai-settings.index')" class="border border-gray-200 rounded-xl px-3 py-2 font-bold hover:bg-gray-50">⚙️ Motor y datos</Link>
                    <Link :href="route('ai-turns.index')" class="border border-gray-200 rounded-xl px-3 py-2 font-bold hover:bg-gray-50">📜 Registro</Link>
                </div>
            </div>

            <div class="grid grid-cols-1 xl:grid-cols-5 gap-5">
                <!-- Editor -->
                <div class="xl:col-span-3 space-y-4">
                    <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs space-y-4">
                        <div class="flex items-center justify-between">
                            <h2 class="font-bold text-sm text-gray-900">Instrucciones del negocio</h2>
                            <span v-if="previewVersion" class="text-[11px] bg-amber-100 text-amber-800 font-bold px-2 py-0.5 rounded-lg">Editando a partir de la versión {{ previewVersion }}</span>
                            <span v-else-if="dirty" class="text-[11px] bg-amber-100 text-amber-800 font-bold px-2 py-0.5 rounded-lg">Cambios sin guardar</span>
                        </div>

                        <div v-for="(title, key) in sectionTitles" :key="key">
                            <label class="block text-xs font-bold text-gray-700">{{ title }}</label>
                            <p class="text-[11px] text-gray-400 mb-1">{{ hints[key] }}</p>
                            <textarea v-model="form.sections[key]" rows="5"
                                      class="w-full border border-gray-200 rounded-xl p-3 text-xs bg-gray-50/50 leading-relaxed focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500"></textarea>
                            <p v-if="form.errors[`sections.${key}`]" class="text-[11px] text-red-600">{{ form.errors[`sections.${key}`] }}</p>
                        </div>

                        <div class="bg-slate-50 border border-slate-200 rounded-xl p-3 text-[11px] text-slate-600">
                            Además, la IA siempre sigue las <b>reglas del sistema</b>: precios, delivery y pagos salen solo del catálogo; el total del pedido lo calcula el sistema; nunca confirma pagos; un "ya pagué" sin foto no es comprobante.
                        </div>

                        <div class="flex flex-col sm:flex-row gap-2">
                            <input v-model="form.note" type="text" maxlength="200" placeholder="Nota de la versión (opcional): qué cambiaste"
                                   class="flex-1 border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50" />
                            <button @click="publish" :disabled="form.processing"
                                    class="bg-blue-600 hover:bg-blue-700 text-white font-bold px-5 py-2.5 rounded-xl text-xs disabled:opacity-50">
                                Guardar y usar esta versión
                            </button>
                        </div>
                    </div>

                    <!-- Historial -->
                    <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs">
                        <h2 class="font-bold text-sm text-gray-900 mb-3">Historial de versiones</h2>
                        <p v-if="!versions.length" class="text-xs text-gray-500">Aún no hay versiones guardadas: la IA usa el texto de ejemplo de arriba.</p>
                        <ul class="divide-y divide-gray-100 text-xs">
                            <li v-for="v in versions" :key="v.id" class="py-2.5 flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-bold text-gray-900">
                                        Versión {{ v.version }}
                                        <span v-if="v.id === activeVersionId" class="ml-1 text-[10px] bg-emerald-100 text-emerald-800 px-1.5 py-0.5 rounded-md">EN USO</span>
                                    </p>
                                    <p class="text-gray-500 truncate">{{ v.created_at }} · {{ v.author || 'Sistema' }}<span v-if="v.note"> · {{ v.note }}</span></p>
                                </div>
                                <div class="flex gap-1.5 shrink-0">
                                    <button @click="loadVersion(v)" class="px-2.5 py-1 rounded-lg bg-gray-100 hover:bg-gray-200 font-bold">Ver</button>
                                    <button v-if="v.id !== activeVersionId" @click="activate(v)" class="px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 hover:bg-blue-100 font-bold">Volver a esta</button>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Simulador -->
                <div class="xl:col-span-2">
                    <div class="bg-white rounded-2xl border border-gray-100 shadow-2xs flex flex-col h-[78vh] xl:sticky xl:top-4">
                        <div class="p-4 border-b border-gray-100 flex items-center justify-between gap-2">
                            <div>
                                <h2 class="font-bold text-sm text-gray-900">Simulador</h2>
                                <p class="text-[11px] text-gray-500">No envía nada por WhatsApp ni crea pedidos reales.</p>
                            </div>
                            <button @click="resetChat" class="text-xs font-bold text-gray-500 hover:text-gray-800">Reiniciar</button>
                        </div>

                        <div class="px-4 py-2 border-b border-gray-100 flex flex-wrap items-center gap-3 text-[11px]">
                            <label class="flex items-center gap-1.5"><input type="checkbox" v-model="useDraft" class="rounded h-3.5 w-3.5" /> Probar el texto del editor (sin guardar)</label>
                            <input v-model="customerName" type="text" class="border border-gray-200 rounded-lg px-2 py-1 text-[11px] w-36" placeholder="Nombre del cliente" />
                        </div>

                        <div ref="chatBox" class="flex-1 overflow-y-auto p-4 space-y-2 bg-[#efeae2]">
                            <p v-if="!chat.length" class="text-center text-[11px] text-gray-500 mt-8">Escribe como si fueras un cliente.</p>
                            <div v-for="(m, i) in chat" :key="i" :class="m.role === 'user' ? 'flex justify-end' : m.role === 'assistant' ? 'flex justify-start' : 'flex justify-center'">
                                <div v-if="m.role === 'note'" class="text-[10px] bg-white/70 text-gray-600 rounded-lg px-2 py-1">{{ m.content }}</div>
                                <div v-else :class="['max-w-[85%] rounded-xl px-3 py-2 text-xs whitespace-pre-wrap shadow-2xs', m.role === 'user' ? 'bg-[#d9fdd3]' : 'bg-white']">
                                    <span v-if="m.image" class="block text-[10px] text-gray-500 mb-0.5">🖼️ con imagen</span>{{ m.content }}
                                </div>
                            </div>
                            <div v-if="simulating" class="flex justify-start"><div class="bg-white rounded-xl px-3 py-2 text-xs text-gray-400">escribiendo…</div></div>
                        </div>

                        <div v-if="simError" class="px-4 py-2 text-[11px] bg-red-50 text-red-700">{{ simError }}</div>
                        <div v-if="lastTurn" class="px-4 py-1.5 text-[10px] text-gray-500 border-t border-gray-100">
                            {{ lastTurn.tokens.input + lastTurn.tokens.output }} tokens · US$ {{ Number(lastTurn.cost).toFixed(5) }} · {{ (lastTurn.duration_ms / 1000).toFixed(1) }} s
                            <span v-if="lastTurn.tools?.length"> · herramientas: {{ lastTurn.tools.map(t => t.name).join(', ') }}</span>
                        </div>

                        <form @submit.prevent="simulate" class="p-3 border-t border-gray-100 flex items-center gap-2">
                            <label class="text-[11px] flex items-center gap-1 shrink-0" title="Simula que el cliente envía una foto (por ejemplo, un comprobante)">
                                <input type="checkbox" v-model="sendImage" class="rounded h-3.5 w-3.5" /> 🖼️
                            </label>
                            <input v-model="draftText" type="text" maxlength="4000" placeholder="Mensaje del cliente…" class="flex-1 border border-gray-200 rounded-xl px-3 py-2 text-xs" />
                            <button type="submit" :disabled="simulating" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2 rounded-xl text-xs disabled:opacity-50">Enviar</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
