<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ref, computed, onMounted } from 'vue';
import echo from '@/echo';

const props = defineProps({
    users: Array,
});

const searchQuery = ref('');
const users = ref([...props.users]); // copia reactiva

// Filtrar usuarios según búsqueda
const filteredUsers = computed(() => {
    if (!searchQuery.value) return users.value;
    const q = searchQuery.value.toLowerCase();
    return users.value.filter(
        user =>
            user.name.toLowerCase().includes(q) ||
            user.email.toLowerCase().includes(q)
    );
});

onMounted(() => {
    echo.private('internal-inbox.' + usePage().props.auth.user.id)
        .listen('.conversation.updated', (data) => {
            const index = users.value.findIndex(u => u.id === data.user_id);
            if (index !== -1) {
                // Actualizar propiedades
                users.value[index].last_message = data.last_message;
                users.value[index].last_time = data.last_time;
                users.value[index].last_timestamp = data.last_timestamp;
                users.value[index].unread_count = data.unread_count;
            }
            // Reordenar por último timestamp
            users.value.sort((a, b) => (b.last_timestamp || 0) - (a.last_timestamp || 0));
        });
});
</script>

<template>
    <Head title="Chats Internos" />
    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-4 border-b">
                        <h2 class="text-lg font-semibold">Chats Internos</h2>
                        <input
                            v-model="searchQuery"
                            type="text"
                            placeholder="Buscar usuario..."
                            class="w-full border rounded-full px-4 py-2 mt-3 text-sm focus:outline-none focus:ring focus:border-blue-300"
                        />
                    </div>

                    <ul role="list" class="divide-y divide-gray-200">
                        <li v-for="user in filteredUsers" :key="user.id" class="hover:bg-gray-50">
                            <Link
                                :href="route('internal-chat.show', user.id)"
                                class="flex items-center space-x-4 p-4"
                            >
                                <div class="flex-shrink-0">
                                    <div class="h-10 w-10 rounded-full bg-gray-300 flex items-center justify-center text-white font-bold">
                                        {{ user.name.charAt(0).toUpperCase() }}
                                    </div>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <div class="flex justify-between items-center">
                                        <p class="text-sm font-medium text-gray-900 truncate">
                                            {{ user.name }}
                                        </p>
                                        <span v-if="user.last_time" class="text-xs text-gray-500">{{ user.last_time }}</span>
                                    </div>
                                    <p class="text-xs text-gray-500 truncate">
                                        {{ user.last_message || 'Sin mensajes' }}
                                    </p>
                                </div>
                                <span v-if="user.unread_count > 0"
                                      class="bg-red-500 text-white text-xs font-bold px-2 py-0.5 rounded-full">
                                    {{ user.unread_count }}
                                </span>
                            </Link>
                        </li>
                    </ul>

                    <div v-if="filteredUsers.length === 0" class="p-8 text-center text-gray-500">
                        No se encontraron usuarios.
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>