<script setup>
import { ref, onMounted } from 'vue';

const props = defineProps({
    conversationId: Number,
});
const emit = defineEmits(['close']);

const templates = ref([]);
const selected = ref(null);
const params = ref([]);

async function load() {
    try {
        const url = typeof route === 'function' ? route('templates.index') : '/api/templates';

        const res = await fetch(url, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
            }
        });

        if (!res.ok) {
            throw new Error(`Error en el servidor (Status HTTP: ${res.status})`);
        }

        const data = await res.json();
        templates.value = data;
    } catch (e) {
        console.error('Error al consultar /api/templates:', e);
        alert(`No se pudieron cargar las plantillas: ${e.message}`);
    }
}

function select(tpl) {
    selected.value = tpl;
    // Detectar variables {{1}}, {{2}}, etc.
    const matches = tpl.components?.find(c => c.type === 'BODY')?.text?.match(/\{\{\d+\}\}/g) || [];
    params.value = matches.map(() => '');
}

async function send() {
    const body = {
        template_name: selected.value.name,
        language: selected.value.language,
        parameters: params.value,
    };
    try {
        const res = await fetch(route('templates.send', props.conversationId), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            },
            body: JSON.stringify(body),
        });
        if (res.ok) {
            emit('close');
        } else {
            const err = await res.json();
            alert(err.error || 'Error al enviar');
        }
    } catch (e) {
        alert('Error de conexión');
    }
}

onMounted(load);
</script>

<template>
    <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
        <div class="bg-white rounded-lg p-6 w-full max-w-md relative max-h-[90vh] flex flex-col">
            <button @click="$emit('close')" class="absolute top-3 right-4 text-gray-500 hover:text-gray-700 text-xl">&times;</button>
            <h3 class="text-lg font-semibold mb-4">📩 Enviar Template</h3>

            <!-- Paso 1: elegir template -->
            <div v-if="!selected" class="flex-1 overflow-y-auto space-y-2">
                <div v-for="tpl in templates" :key="tpl.id" @click="select(tpl)"
                     class="p-3 border rounded cursor-pointer hover:bg-gray-50 transition-colors">
                    <!-- ✅ Nombre real mapeado -->
                    <p class="font-medium text-sm text-gray-800">{{ tpl.name || tpl.nombre || 'Plantilla sin nombre' }}</p>
                    <p class="text-xs text-gray-500 uppercase">{{ tpl.category || 'UTILITY' }} • {{ tpl.language }}</p>
                </div>
            </div>

            <!-- Paso 2: rellenar variables -->
            <div v-else class="flex-1 overflow-y-auto">
                <button @click="selected = null" class="text-blue-600 text-sm mb-3 hover:underline">&larr; Volver</button>
                <p class="font-medium mb-2">{{ selected.name }}</p>
                
                <div v-if="params.length === 0" class="text-xs text-gray-500 my-2">
                    Esta plantilla no requiere parámetros adicionales.
                </div>

                <div v-for="(param, i) in params" :key="i" class="mb-2">
                    <input v-model="params[i]" :placeholder="`Parámetro ${i+1}`"
                           class="w-full border rounded px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-blue-500" />
                </div>
                
                <button @click="send" class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded mt-3 text-sm w-full transition-colors">
                    Enviar Template
                </button>
            </div>
        </div>
    </div>
</template>