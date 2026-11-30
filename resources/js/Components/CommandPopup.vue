<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { router } from '@inertiajs/vue3';

const props = defineProps({
    searchText: String,
    conversationId: Number,
});
const emit = defineEmits(['close', 'sending']);

const groupedData = ref({});           // datos agrupados de la API
const allCommandsFlat = ref([]);       // lista plana para filtro y teclado
const selectedIndex = ref(0);

async function loadCommands() {
    try {
        const res = await fetch('/api/quick-replies');
        if (res.ok) {
            const data = await res.json();
            groupedData.value = data;
            const flat = [];
            for (const [categoria, grupo] of Object.entries(data)) {
                for (const cmd of grupo.comandos) {
                    flat.push({
                        ...cmd,
                        categoria,
                        icono: grupo.icono,
                    });
                }
            }
            allCommandsFlat.value = flat;
        }
    } catch (e) {
        console.error('Error cargando comandos', e);
    }
}

const filtered = computed(() => {
    const search = props.searchText.replace('/', '').toLowerCase().trim();
    if (!search) return allCommandsFlat.value;
    return allCommandsFlat.value.filter(cmd =>
        cmd.atajo.toLowerCase().includes('/' + search) ||
        cmd.titulo.toLowerCase().includes(search)
    );
});

const groupedCommands = computed(() => {
    const grouped = {};
    filtered.value.forEach(cmd => {
        const catNombre = cmd.categoria || 'Sin categoría';
        if (!grouped[catNombre]) {
            grouped[catNombre] = { icono: cmd.icono, comandos: [] };
        }
        grouped[catNombre].comandos.push(cmd);
    });
    return grouped;
});

function getGlobalIndex(cmd) {
    return filtered.value.indexOf(cmd);
}

function selectCommand(cmd) {
    emit('close');
    sendCommand(cmd);
}

let inFlight = false;

async function sendCommand(cmd) {
    if (inFlight) return;
    inFlight = true;
    emit('sending', true);
    try {
        const res = await fetch(route('chat.quick-reply.send', { conversation: props.conversationId }), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-XSRF-TOKEN': window.xsrfToken(),
            },
            body: JSON.stringify({ quick_reply_id: cmd.id, client_id: crypto.randomUUID() }),
        });
        if (!res.ok) throw new Error('Error');
    } catch (e) {
         console.error('Error al enviar comando:', e); 
    } finally {
        inFlight = false;
        emit('sending', false);
    }
}

function onKeyDown(e) {
    const total = filtered.value.length;
    if (total === 0) return;
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        selectedIndex.value = Math.min(selectedIndex.value + 1, total - 1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        selectedIndex.value = Math.max(selectedIndex.value - 1, 0);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        const cmd = filtered.value[selectedIndex.value];
        if (cmd) selectCommand(cmd);
    }
}

watch(() => props.searchText, () => {
    selectedIndex.value = 0;
}, { immediate: true });

onMounted(loadCommands);
</script>

<template>
    <div v-if="filtered.length"
         class="absolute bottom-full left-0 right-0 mb-2 bg-white border rounded-lg shadow-lg max-h-80 overflow-y-auto z-50"
         @keydown="onKeyDown">
        
        <!-- Encabezado -->
        <div class="px-3 py-2 bg-gray-100 border-b text-xs text-gray-500 font-medium">
            ⚡ Respuestas Rápidas – Escribe / + comando
        </div>

        <!-- Lista agrupada por categoría -->
        <div v-for="(grupo, categoria) in groupedCommands" :key="categoria" class="border-b last:border-b-0">
            <!-- Nombre de categoría -->
            <div class="px-3 py-2 bg-gray-50 font-semibold text-sm text-gray-600 flex items-center gap-1">
                <span v-if="grupo.icono">{{ grupo.icono }}</span>
                <span>{{ categoria }}</span>
            </div>
            <!-- Comandos -->
            <div v-for="cmd in grupo.comandos" :key="cmd.id"
                 @click="selectCommand(cmd)"
                 :class="[
                     'p-3 cursor-pointer flex items-center gap-3 hover:bg-gray-100 transition',
                     selectedIndex === getGlobalIndex(cmd) ? 'bg-blue-50' : ''
                 ]">
                <span class="font-mono text-blue-700 text-sm w-24 truncate">{{ cmd.atajo }}</span>
                <span class="text-sm text-gray-700 flex-1">{{ cmd.titulo }}</span>
                <span class="text-xs">
                    {{ cmd.tipo === 'imagen' ? '🖼️' : cmd.tipo === 'documento' ? '📄' : cmd.tipo === 'link' ? '🔗' : '' }}
                </span>
            </div>
        </div>
    </div>
</template>