<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { FileText, Image, Link2, Zap } from 'lucide-vue-next';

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

// El cuadro de texto conserva el foco y le pasa las flechas y Enter.
defineExpose({ onKeyDown, hasResults: () => filtered.value.length > 0 });
</script>

<template>
    <div v-if="filtered.length" class="absolute inset-x-0 bottom-full z-50 mb-2 max-h-80 overflow-y-auto rounded-xl border border-line bg-surface shadow-pop">
        <div class="sticky top-0 flex items-center gap-1.5 border-b border-line bg-subtle px-3 py-2 text-xs font-medium text-fg-subtle">
            <Zap class="h-3.5 w-3.5 text-primary" /> Respuestas rápidas
            <span class="ml-auto"><kbd class="ui-kbd">↑</kbd> <kbd class="ui-kbd">↓</kbd> <kbd class="ui-kbd">Enter</kbd></span>
        </div>
        <div v-for="(grupo, categoria) in groupedCommands" :key="categoria">
            <p class="px-3 pb-1 pt-2 text-2xs font-semibold uppercase tracking-wide text-fg-subtle">{{ categoria }}</p>
            <button
                v-for="cmd in grupo.comandos"
                :key="cmd.id"
                type="button"
                :class="['flex w-full items-center gap-3 px-3 py-2 text-left text-sm', selectedIndex === getGlobalIndex(cmd) ? 'bg-primary-soft' : 'hover:bg-subtle']"
                @mousedown.prevent="selectCommand(cmd)"
            >
                <span class="w-24 truncate font-mono text-xs text-primary">{{ cmd.atajo }}</span>
                <span class="flex-1 truncate text-fg">{{ cmd.titulo }}</span>
                <component :is="cmd.tipo === 'imagen' ? Image : cmd.tipo === 'documento' ? FileText : cmd.tipo === 'link' ? Link2 : null" v-if="['imagen','documento','link'].includes(cmd.tipo)" class="h-4 w-4 text-fg-subtle" />
            </button>
        </div>
    </div>
</template>
