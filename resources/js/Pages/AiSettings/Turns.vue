<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    turns: Object,
    filter: String,
});

const filters = {
    all: 'Todos',
    live: 'Clientes reales',
    simulation: 'Simulador',
    errors: 'Con error',
};

const open = ref(null);
const toggle = (id) => (open.value = open.value === id ? null : id);
const pretty = (value) => JSON.stringify(value, null, 2);
</script>

<template>
    <Head title="Registro de la IA" />
    <AuthenticatedLayout>
        <div class="p-4 sm:p-6 max-w-6xl mx-auto space-y-4 min-h-screen">
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">📜 Registro de la IA</h1>
                    <p class="text-xs text-gray-500 mt-0.5">Cada respuesta: qué vio, qué herramientas usó, qué respondió y cuánto costó.</p>
                </div>
                <div class="flex flex-wrap gap-1.5 text-xs font-bold">
                    <Link v-for="(label, key) in filters" :key="key" :href="route('ai-turns.index', { filter: key })" preserve-scroll
                          :class="['px-3 py-1.5 rounded-xl', filter === key ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200']">
                        {{ label }}
                    </Link>
                </div>
            </div>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-2xs divide-y divide-gray-100">
                <p v-if="!turns.data.length" class="p-6 text-center text-xs text-gray-500">Todavía no hay registros.</p>

                <div v-for="t in turns.data" :key="t.id" class="text-xs">
                    <button @click="toggle(t.id)" class="w-full text-left p-4 hover:bg-gray-50 flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-4">
                        <span class="text-gray-400 w-32 shrink-0">{{ t.created_at }}</span>
                        <span class="w-40 shrink-0 font-bold text-gray-800 truncate">
                            <template v-if="t.is_simulation">🧪 Simulador</template>
                            <template v-else-if="t.contact">{{ t.contact }}</template>
                            <template v-else>Automatización</template>
                        </span>
                        <span class="flex-1 truncate" :class="t.status === 'error' ? 'text-red-600' : 'text-gray-600'">
                            {{ t.status === 'error' ? '⚠️ ' + t.error : (t.reply || '(sin texto)') }}
                        </span>
                        <span class="text-gray-400 shrink-0">
                            <span v-if="t.tool_calls?.length">🔧 {{ t.tool_calls.length }} · </span>
                            US$ {{ Number(t.cost).toFixed(5) }} · {{ (t.duration_ms / 1000).toFixed(1) }} s
                        </span>
                    </button>

                    <div v-if="open === t.id" class="px-4 pb-4 space-y-3">
                        <div class="flex flex-wrap gap-3 text-[11px] text-gray-500">
                            <span>{{ t.provider }} · {{ t.model }}</span>
                            <span>{{ t.input_tokens }} tokens de entrada · {{ t.output_tokens }} de salida</span>
                            <Link v-if="t.conversation_id" :href="route('chat.show', t.conversation_id)" class="text-blue-600 font-bold">Abrir chat</Link>
                        </div>

                        <div v-if="t.reply" class="bg-emerald-50 border border-emerald-100 rounded-xl p-3 whitespace-pre-wrap">{{ t.reply }}</div>

                        <div v-if="t.tool_calls?.length">
                            <p class="font-bold text-gray-700 mb-1">Herramientas</p>
                            <div v-for="(call, i) in t.tool_calls" :key="i" class="border border-gray-100 rounded-xl p-3 mb-2">
                                <p class="font-bold text-gray-800">{{ call.name }}</p>
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-2 mt-1">
                                    <pre class="bg-gray-50 rounded-lg p-2 overflow-x-auto text-[10px]">{{ pretty(call.arguments) }}</pre>
                                    <pre class="bg-gray-50 rounded-lg p-2 overflow-x-auto text-[10px]" :class="call.result?.error ? 'text-red-700' : ''">{{ pretty(call.result) }}</pre>
                                </div>
                            </div>
                        </div>

                        <details>
                            <summary class="cursor-pointer font-bold text-gray-700">Lo que vio la IA ({{ t.input?.length || 0 }} mensajes)</summary>
                            <div class="mt-2 space-y-1">
                                <div v-for="(m, i) in t.input" :key="i" class="rounded-lg p-2" :class="m.role === 'user' ? 'bg-[#d9fdd3]' : 'bg-gray-50'">
                                    <span class="font-bold text-[10px] uppercase text-gray-500">{{ m.role === 'user' ? 'Cliente' : 'Negocio' }}</span>
                                    <span v-if="m.images" class="text-[10px] text-gray-500"> · {{ m.images }}</span>
                                    <p class="whitespace-pre-wrap">{{ m.content }}</p>
                                </div>
                            </div>
                        </details>
                    </div>
                </div>
            </div>

            <div v-if="turns.last_page > 1" class="flex justify-center gap-1 text-xs">
                <template v-for="link in turns.links" :key="link.label">
                    <Link v-if="link.url" :href="link.url" preserve-scroll v-html="link.label"
                          :class="['px-3 py-1.5 rounded-lg', link.active ? 'bg-blue-600 text-white' : 'bg-white border border-gray-200']" />
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
