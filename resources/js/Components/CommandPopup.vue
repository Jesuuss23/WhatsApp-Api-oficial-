<script setup>
import { ref, watch, onMounted } from 'vue';

const props = defineProps({
    searchText: String,      
    conversationId: Number,
});
const emit = defineEmits(['close', 'sending']);

const allCommands = ref([]);
const filtered = ref([]);
const selectedIndex = ref(0);

async function loadCommands() {
    try {
        const res = await fetch('/api/quick-replies');
        if (res.ok) {
            const data = await res.json();

            const lista = [];
            for (const categoria in data) {
                for (const cmd of data[categoria]) {
                    lista.push({ ...cmd, categoria });
                }
            }
            allCommands.value = lista;
        }
    } catch (e) {
        console.error('Error cargando comandos', e);
    }
}

function filterCommands() {
    const search = props.searchText.replace('/', '').toLowerCase().trim();
    if (!search) {
        filtered.value = allCommands.value;
    } else {
        filtered.value = allCommands.value.filter(cmd =>
            cmd.atajo.toLowerCase().includes('/' + search) ||
            cmd.titulo.toLowerCase().includes(search)
        );
    }
    selectedIndex.value = 0;
}

function selectCommand(cmd) {
    emit('close');
    sendCommand(cmd);
}

async function sendCommand(cmd) {
    emit('sending', true);
    try {
        const res = await fetch(route('chat.quick-reply.send', { conversation: props.conversationId }), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            },
            body: JSON.stringify({ quick_reply_id: cmd.id }),
        });
        if (!res.ok) throw new Error('Error');
    } catch (e) {
        alert('Error al enviar comando');
    } finally {
        emit('sending', false);
    }
}

function onKeyDown(e) {
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        selectedIndex.value = Math.min(selectedIndex.value + 1, filtered.value.length - 1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        selectedIndex.value = Math.max(selectedIndex.value - 1, 0);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        if (filtered.value[selectedIndex.value]) {
            selectCommand(filtered.value[selectedIndex.value]);
        }
    }
}

watch(() => props.searchText, filterCommands, { immediate: true });
onMounted(loadCommands);
</script>

<template>
    <div v-if="filtered.length" class="absolute bottom-full left-0 right-0 mb-2 bg-white border rounded-lg shadow-lg max-h-60 overflow-y-auto z-50">
        <div v-for="(cmd, idx) in filtered" :key="cmd.id"
             @click="selectCommand(cmd)"
             :class="['p-3 cursor-pointer flex items-center gap-3 hover:bg-gray-100', idx === selectedIndex ? 'bg-blue-50' : '']">
            <span class="font-mono text-blue-700 text-sm w-24 truncate">{{ cmd.atajo }}</span>
            <span class="text-sm text-gray-700 flex-1">{{ cmd.titulo }}</span>
            <span v-if="cmd.tipo !== 'texto'" class="text-xs text-gray-500">{{ cmd.tipo === 'imagen' ? '🖼️' : '📄' }}</span>
        </div>
    </div>
</template>