<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ref, watch, reactive, computed } from 'vue';
import echo from '@/echo';
import { onMounted } from 'vue';
import NewChatModal from '@/Components/NewChatModal.vue';
const showNewChatModal = ref(false);
const page = usePage();
const myUserId = computed(() => page.props.auth.user.id);

function colorFor(conv) {
    if (!conv.ultimo_lector_id) {
        return conv.unread_count > 0 ? 'red' : null;
    }
    return conv.ultimo_lector_id === myUserId.value ? 'green' : 'blue';
}
const props = defineProps({
    conversations: Array,
    allTags: Array,
    filters: Object,
});

const filtros = reactive({
    tag_id: props.filters.tag_id || null,
    search: props.filters.search || '',
    estado: props.filters.estado || null,
    asignado_a: props.filters.asignado_a || null,
});

const search = ref(props.filters.search || '');
const activeTagId = ref(props.filters.tag_id || null);
let searchTimeout = null;

function setFilter(key, value) {
    filtros[key] = value;
    router.get(route('chat.index'), {
        search: filtros.search || null,
        tag_id: filtros.tag_id || null,
        estado: filtros.estado || null,
        asignado_a: filtros.asignado_a || null,
    }, {
        preserveState: true,
        replace: true,
    });
}

// Búsqueda con debounce (espera 300ms después de dejar de escribir)
function doSearch() {
    filtros.search = search.value;
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => {
        router.get(route('chat.index'), {
            search: filtros.search || null,
            tag_id: filtros.tag_id || null,
            estado: filtros.estado || null,
            asignado_a: filtros.asignado_a || null,
        }, { preserveState: true, replace: true });
    }, 300);
}

// Filtrar por tag
function filterByTag(tagId) {
    if (activeTagId.value === tagId) {
        activeTagId.value = null; // Deseleccionar
    } else {
        activeTagId.value = tagId;
    }
    router.get(route('chat.index'), {
        search: search.value || null,
        tag_id: activeTagId.value || null,
    }, {
        preserveState: true,
        replace: true,
    });
}

// Ver todos (quitar filtro de tag)
function clearFilter() {
    activeTagId.value = null;
    router.get(route('chat.index'), {
        search: search.value || null,
        tag_id: null,
    }, {
        preserveState: true,
        replace: true,
    });
}

onMounted(() => {
    echo.channel('conversations')
        .listen('.conversation.updated', (data) => {
            const conv = data.conversation ?? data;
            const index = props.conversations.findIndex(c => c.id === conv.id);
            if (index !== -1) {
                Object.assign(props.conversations[index], conv);
                const item = props.conversations.splice(index, 1)[0];
                props.conversations.unshift(item);
            } else {
                props.conversations.unshift(conv);
            }
        });
});

</script>

<template>
    <Head title="Conversaciones" />

    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    
                    <!-- Encabezado -->
                    <div class="p-4 border-b">
                        <h2 class="text-lg font-semibold">Conversaciones activas</h2>
                    </div>
                    <div>
                        <button @click="showNewChatModal = true" class="bg-blue-500 text-white px-4 py-2 rounded-full text-sm">
                            + Nuevo Chat
                        </button>

                        <NewChatModal v-if="showNewChatModal" @close="showNewChatModal = false" />
                    </div>

                    <!-- Buscador -->
                    <div class="p-4 border-b">
                        <input v-model="search" @input="doSearch"
                               type="text"
                               placeholder="Buscar por nombre o número..."
                               class="w-full border rounded-full px-4 py-2 focus:outline-none focus:ring focus:border-blue-300 text-sm" />
                    </div>
                    <!-- Filtros rápidos de estado y asignación -->
                    <div class="px-4 py-2 border-b flex flex-wrap gap-2">
                        <button @click="setFilter('estado', null)" 
                                :class="['px-3 py-1 rounded-full text-sm', !filtros.estado ? 'bg-blue-500 text-white' : 'bg-gray-200']">
                            Todos
                        </button>
                        <button @click="setFilter('estado', 'bot')"
                                :class="['px-3 py-1 rounded-full text-sm', filtros.estado === 'bot' ? 'bg-blue-500 text-white' : 'bg-gray-200']">
                            🤖 Bot
                        </button>
                        <button @click="setFilter('estado', 'humano')"
                                :class="['px-3 py-1 rounded-full text-sm', filtros.estado === 'humano' ? 'bg-blue-500 text-white' : 'bg-gray-200']">
                            👤 Humano
                        </button>
                        
                        <span class="border-r mx-2"></span>
                        
                        <button @click="setFilter('asignado_a', null)"
                                :class="['px-3 py-1 rounded-full text-sm', !filtros.asignado_a ? 'bg-blue-500 text-white' : 'bg-gray-200']">
                            Todos
                        </button>
                        <button @click="setFilter('asignado_a', 'mi')"
                                :class="['px-3 py-1 rounded-full text-sm', filtros.asignado_a === 'mi' ? 'bg-blue-500 text-white' : 'bg-gray-200']">
                            Mis Chats
                        </button>
                        <button @click="setFilter('asignado_a', 'sin_asignar')"
                                :class="['px-3 py-1 rounded-full text-sm', filtros.asignado_a === 'sin_asignar' ? 'bg-blue-500 text-white' : 'bg-gray-200']">
                            Sin asignar
                        </button>
                    </div>

                    <!-- Filtro de etiquetas -->
                    <div class="p-4 border-b overflow-x-auto">
                        <div class="flex space-x-2 min-w-max">
                            <!-- Botón "Todas" -->
                            <button @click="clearFilter"
                                    :class="[
                                        'px-3 py-1.5 rounded-full text-sm font-medium transition whitespace-nowrap',
                                        !activeTagId ? 'bg-blue-500 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                                    ]">
                                Todas
                            </button>
                            <!-- Tags -->
                            <button v-for="tag in allTags" :key="tag.id"
                                    @click="filterByTag(tag.id)"
                                    :class="[
                                        'px-3 py-1.5 rounded-full text-sm font-medium transition whitespace-nowrap flex items-center space-x-1.5',
                                        activeTagId === tag.id ? 'ring-2 ring-offset-1' : ''
                                    ]"
                                    :style="{
                                        backgroundColor: activeTagId === tag.id ? tag.color_hex : tag.color_hex + '20',
                                        color: activeTagId === tag.id ? '#fff' : tag.color_hex
                                    }">
                                <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: tag.color_hex }"></span>
                                <span>{{ tag.nombre }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- Lista de conversaciones -->
                    <ul role="list" class="divide-y divide-gray-200">
                        <Link :href="route('chat.show', conv.id)" v-for="conv in conversations" :key="conv.id" class="block hover:bg-gray-50">
                            <li class="p-4 cursor-pointer flex items-start space-x-3">
                                <div class="flex-shrink-0">
                                    <div class="h-10 w-10 rounded-full bg-gray-300 flex items-center justify-center text-white font-bold">
                                        {{ conv.contact_name.charAt(0).toUpperCase() }}
                                    </div>
                                </div>
                                <!-- Dentro del <li> de cada conversación -->
                                <div class="flex-1 min-w-0">
                                    <div class="flex justify-between">
                                            <div class="flex items-center space-x-2 min-w-0">
                                                <p class="text-sm font-medium text-gray-900 truncate">{{ conv.contact_name }}</p>

                                                <!-- Tags en móvil (solo 2 visibles) -->
                                                <div class="flex space-x-1 flex-shrink-0 md:hidden">
                                                    <span v-for="(tag, index) in conv.tags.slice(0, 2)" :key="tag.id"
                                                        class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium text-white truncate max-w-[80px]"
                                                        :style="{ backgroundColor: tag.color_hex }">
                                                        {{ tag.nombre }}
                                                    </span>
                                                    <span v-if="conv.tags.length > 2"
                                                        class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-gray-200 text-gray-600">
                                                        +{{ conv.tags.length - 2 }}
                                                    </span>
                                                </div>

                                                <!-- Tags en escritorio (todos visibles) -->
                                                <div class="hidden md:flex space-x-1 flex-shrink-0 flex-wrap gap-1">
                                                    <span v-for="tag in conv.tags" :key="tag.id"
                                                        class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium text-white"
                                                        :style="{ backgroundColor: tag.color_hex }">
                                                        {{ tag.nombre }}
                                                    </span>
                                            </div>
                                        </div>
                                        <p class="text-xs text-gray-500 flex-shrink-0 ml-2">{{ conv.last_time }}</p>
                                    </div>
                                    <p class="text-sm text-gray-500 truncate">{{ conv.last_message || 'Sin mensajes' }}</p>
                                    <div class="flex items-center mt-1 text-xs text-gray-600 space-x-2">
                                        <!-- Badge de estado (bot/humano) -->
                                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full"
                                            :class="{
                                                'bg-green-100 text-green-800': conv.estado === 'en_atencion',
                                                'bg-yellow-100 text-yellow-800': conv.estado === 'pendiente',
                                                'bg-blue-100 text-blue-800': conv.estado === 'bot',
                                                'bg-yellow-100 text-orange-800': conv.estado === 'humano'
                                            }">
                                            {{ conv.estado === 'bot' ? 'Bot' : 'Humano' }}
                                        </span>
                                        <!-- Atendido por -->
                                        <span v-if="conv.asignado_a">
                                            · Atendido por: {{ conv.asignado_a }}
                                        </span>
                                        <span v-else>
                                            · Sin asignar
                                        </span>
                                        <!-- Último mensaje del asesor hace... -->
                                        <span v-if="conv.ultimo_agente">
                                            · Últ. resp: {{ conv.ultimo_agente }} ({{ conv.ultimo_mensaje_agente_hace }})
                                        </span>
                                        <!-- Contador de no leídos -->
                                    <span v-if="colorFor(conv)"
                                        :class="[
                                            'ml-auto text-white text-xs font-bold px-2 py-0.5 rounded-full',
                                            colorFor(conv) === 'red' ? 'bg-red-500' : colorFor(conv) === 'green' ? 'bg-green-500' : 'bg-blue-500'
                                        ]">
                                        <template v-if="colorFor(conv) === 'red'">{{ conv.unread_count }}</template>
                                        <template v-else>✓</template>
                                    </span>
                                    </div>
                                </div>
                            </li>
                        </Link>
                    </ul>
                    
                    <!-- Mensaje cuando no hay resultados -->
                    <div v-if="conversations.length === 0" class="p-8 text-center text-gray-500">
                        <p class="text-lg mb-2">😕 No se encontraron conversaciones</p>
                        <p class="text-sm">Intenta con otros filtros o términos de búsqueda</p>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>