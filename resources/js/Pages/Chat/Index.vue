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
    echo.private('conversations')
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
        <div class="py-6 bg-gray-50/50 min-h-screen">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-2xl border border-gray-100">
                    
                    <!-- Encabezado Principal -->
                    <div class="p-5 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white">
                        <div>
                            <h2 class="text-xl font-bold text-gray-900 tracking-tight">Conversaciones activas</h2>
                            <p class="text-xs text-gray-500 mt-0.5">Gestiona y responde las interacciones con tus clientes en tiempo real</p>
                        </div>
                        <div>
                            <button @click="showNewChatModal = true" 
                                    class="inline-flex items-center justify-center bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-medium px-4 py-2.5 rounded-xl text-sm transition-all shadow-sm shadow-blue-200 gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                                </svg>
                                <span>Nuevo Chat</span>
                            </button>

                            <NewChatModal v-if="showNewChatModal" @close="showNewChatModal = false" />
                        </div>
                    </div>

                    <!-- Buscador -->
                    <div class="p-4 bg-gray-50/50 border-b border-gray-100">
                        <div class="relative">
                            <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-gray-400">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <input v-model="search" @input="doSearch"
                                   type="text"
                                   placeholder="Buscar por nombre, número de WhatsApp o mensaje..."
                                   class="w-full pl-10 pr-4 py-2.5 bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 text-sm transition-all placeholder:text-gray-400 text-gray-800 shadow-sm" />
                        </div>
                    </div>

                    <!-- Filtros rápidos de estado y asignación -->
                    <div class="px-5 py-3 border-b border-gray-100 flex flex-wrap items-center gap-2 bg-white text-xs font-medium text-gray-600">
                        <!-- Filtros Estado -->
                        <div class="flex items-center gap-1 bg-gray-100/80 p-1 rounded-xl">
                            <button @click="setFilter('estado', null)" 
                                    :class="['px-3 py-1.5 rounded-lg transition-all', !filtros.estado ? 'bg-white text-blue-600 font-semibold shadow-xs' : 'text-gray-600 hover:text-gray-900']">
                                Todos
                            </button>
                            <button @click="setFilter('estado', 'bot')"
                                    :class="['px-3 py-1.5 rounded-lg transition-all flex items-center gap-1.5', filtros.estado === 'bot' ? 'bg-white text-blue-600 font-semibold shadow-xs' : 'text-gray-600 hover:text-gray-900']">
                                <span>🤖</span> <span>Bot</span>
                            </button>
                            <button @click="setFilter('estado', 'humano')"
                                    :class="['px-3 py-1.5 rounded-lg transition-all flex items-center gap-1.5', filtros.estado === 'humano' ? 'bg-white text-blue-600 font-semibold shadow-xs' : 'text-gray-600 hover:text-gray-900']">
                                <span>👤</span> <span>Humano</span>
                            </button>
                        </div>

                        <div class="h-4 w-[1px] bg-gray-200 mx-1"></div>

                        <!-- Filtros Asignación -->
                        <div class="flex items-center gap-1 bg-gray-100/80 p-1 rounded-xl">
                            <button @click="setFilter('asignado_a', null)"
                                    :class="['px-3 py-1.5 rounded-lg transition-all', !filtros.asignado_a ? 'bg-white text-blue-600 font-semibold shadow-xs' : 'text-gray-600 hover:text-gray-900']">
                                Todos los chats
                            </button>
                            <button @click="setFilter('asignado_a', 'mi')"
                                    :class="['px-3 py-1.5 rounded-lg transition-all', filtros.asignado_a === 'mi' ? 'bg-white text-blue-600 font-semibold shadow-xs' : 'text-gray-600 hover:text-gray-900']">
                                Mis Chats
                            </button>
                            <button @click="setFilter('asignado_a', 'sin_asignar')"
                                    :class="['px-3 py-1.5 rounded-lg transition-all', filtros.asignado_a === 'sin_asignar' ? 'bg-white text-blue-600 font-semibold shadow-xs' : 'text-gray-600 hover:text-gray-900']">
                                Sin asignar
                            </button>
                        </div>
                    </div>

                    <!-- Filtro de etiquetas (Tags Bar) -->
                    <div class="px-5 py-3 border-b border-gray-100 bg-gray-50/30 overflow-x-auto scrollbar-none">
                        <div class="flex items-center space-x-2 min-w-max">
                            <span class="text-xs font-semibold uppercase tracking-wider text-gray-400 mr-1">Etiquetas:</span>
                            
                            <!-- Botón "Todas" -->
                            <button @click="clearFilter"
                                    :class="[
                                        'px-3 py-1 rounded-lg text-xs font-medium transition-all whitespace-nowrap',
                                        !activeTagId ? 'bg-gray-900 text-white shadow-xs' : 'bg-white text-gray-600 border border-gray-200 hover:bg-gray-100'
                                    ]">
                                Todas
                            </button>

                            <!-- Tags -->
                            <button v-for="tag in allTags" :key="tag.id"
                                    @click="filterByTag(tag.id)"
                                    :class="[
                                        'px-3 py-1 rounded-lg text-xs font-medium transition-all whitespace-nowrap flex items-center space-x-1.5 border',
                                        activeTagId === tag.id ? 'ring-2 ring-offset-1 font-semibold shadow-xs' : 'hover:opacity-80'
                                    ]"
                                    :style="{
                                        backgroundColor: activeTagId === tag.id ? tag.color_hex : tag.color_hex + '12',
                                        borderColor: tag.color_hex + '40',
                                        color: activeTagId === tag.id ? '#fff' : tag.color_hex
                                    }">
                                <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: activeTagId === tag.id ? '#fff' : tag.color_hex }"></span>
                                <span>{{ tag.nombre }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- Lista de conversaciones -->
                    <ul role="list" class="divide-y divide-gray-100 bg-white">
                        <Link :href="route('chat.show', conv.id)" v-for="conv in conversations" :key="conv.id" class="block hover:bg-blue-50/30 transition-colors group">
                            <li class="p-4 cursor-pointer flex items-center space-x-4">
                                
                                <!-- Avatar con inicial -->
                                <div class="flex-shrink-0 relative">
                                    <div class="h-12 w-12 rounded-2xl bg-gradient-to-tr from-blue-600 to-indigo-500 flex items-center justify-center text-white font-bold text-lg shadow-sm group-hover:scale-105 transition-transform">
                                        {{ conv.contact_name ? conv.contact_name.charAt(0).toUpperCase() : 'C' }}
                                    </div>
                                    <span v-if="conv.estado === 'en_atencion' || conv.estado === 'humano'" 
                                          class="absolute -bottom-0.5 -right-0.5 h-3.5 w-3.5 rounded-full bg-emerald-500 ring-2 ring-white"></span>
                                </div>

                                <!-- Detalle de la Conversación -->
                                <div class="flex-1 min-w-0">
                                    <div class="flex items-center justify-between mb-1">
                                        <div class="flex items-center space-x-2 min-w-0">
                                            
                                            <!-- Nombre y WhatsApp ID -->
                                            <div class="flex items-baseline space-x-2 truncate">
                                                <p class="text-sm font-bold text-gray-900 group-hover:text-blue-600 transition-colors truncate">
                                                    {{ conv.contact_name }}
                                                </p>
                                                <span v-if="conv.whatsapp_id" class="text-xs text-gray-500 font-mono hidden sm:inline-block">
                                                    ({{ conv.whatsapp_id }})
                                                </span>
                                            </div>

                                            <!-- Tags en móvil (solo 2 visibles) -->
                                            <div class="flex space-x-1 flex-shrink-0 md:hidden">
                                                <span v-for="tag in conv.tags.slice(0, 2)" :key="tag.id"
                                                      class="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-semibold text-white truncate max-w-[70px] shadow-2xs"
                                                      :style="{ backgroundColor: tag.color_hex }">
                                                    {{ tag.nombre }}
                                                </span>
                                                <span v-if="conv.tags.length > 2"
                                                      class="inline-flex items-center px-1.5 py-0.5 rounded-md text-[10px] font-medium bg-gray-100 text-gray-600">
                                                    +{{ conv.tags.length - 2 }}
                                                </span>
                                            </div>

                                            <!-- Tags en escritorio (todos visibles) -->
                                            <div class="hidden md:flex space-x-1 flex-shrink-0 flex-wrap gap-1">
                                                <span v-for="tag in conv.tags" :key="tag.id"
                                                      class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-medium text-white shadow-2xs"
                                                      :style="{ backgroundColor: tag.color_hex }">
                                                    {{ tag.nombre }}
                                                </span>
                                            </div>
                                        </div>

                                        <!-- Hora/Tiempo -->
                                        <p class="text-xs font-medium text-gray-400 flex-shrink-0 ml-2">{{ conv.last_time }}</p>
                                    </div>

                                    <!-- Último mensaje -->
                                    <p class="text-xs text-gray-600 truncate pr-4 leading-relaxed">
                                        {{ conv.last_message || 'Sin mensajes aún' }}
                                    </p>

                                    <!-- Badges informativos de pie de chat -->
                                    <div class="flex items-center mt-2 text-[11px] text-gray-500 space-x-2.5">
                                        
                                        <!-- Badge de estado (bot/humano) -->
                                        <span class="px-2 py-0.5 inline-flex text-[10px] leading-4 font-bold rounded-md uppercase tracking-wider"
                                              :class="{
                                                  'bg-emerald-50 text-emerald-700 border border-emerald-200': conv.estado === 'en_atencion',
                                                  'bg-amber-50 text-amber-700 border border-amber-200': conv.estado === 'pendiente',
                                                  'bg-blue-50 text-blue-700 border border-blue-200': conv.estado === 'bot',
                                                  'bg-orange-50 text-orange-700 border border-orange-200': conv.estado === 'humano'
                                              }">
                                            {{ conv.estado === 'bot' ? '🤖 Bot' : '👤 Humano' }}
                                        </span>

                                        <span class="text-gray-300">•</span>

                                        <!-- Atendido por -->
                                        <span class="text-gray-500 font-medium truncate">
                                            <template v-if="conv.asignado_a">
                                                👤 Asesor: <strong class="text-gray-700">{{ conv.asignado_a }}</strong>
                                            </template>
                                            <template v-else>
                                                <span class="text-gray-400 italic">Sin asignar</span>
                                            </template>
                                        </span>

                                        <!-- Último mensaje del asesor hace... -->
                                        <template v-if="conv.ultimo_agente">
                                            <span class="text-gray-300">•</span>
                                            <span class="text-gray-400 truncate">
                                                Últ. resp: {{ conv.ultimo_agente }} ({{ conv.ultimo_mensaje_agente_hace }})
                                            </span>
                                        </template>

                                        <!-- Contador de no leídos / Check de lectura -->
                                        <span v-if="colorFor(conv)"
                                              :class="[
                                                  'ml-auto text-white text-[11px] font-bold px-2 py-0.5 rounded-full flex items-center justify-center min-w-[20px] h-5 shadow-xs',
                                                  colorFor(conv) === 'red' ? 'bg-red-500' : colorFor(conv) === 'green' ? 'bg-emerald-500' : 'bg-blue-500'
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
                    <div v-if="conversations.length === 0" class="p-12 text-center bg-white">
                        <div class="h-16 w-16 bg-blue-50 text-blue-500 rounded-2xl flex items-center justify-center mx-auto mb-4 text-2xl">
                            🔍
                        </div>
                        <h3 class="text-base font-bold text-gray-900 mb-1">No se encontraron conversaciones</h3>
                        <p class="text-xs text-gray-500 max-w-sm mx-auto">
                            Intenta ajustar los términos de búsqueda o cambiar los filtros de estado y etiquetas para encontrar lo que buscas.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>