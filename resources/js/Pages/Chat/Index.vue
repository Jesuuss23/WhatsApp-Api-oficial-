<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';  

defineProps({
    conversations: Array
});
</script>

<template>
    <Head title="Conversaciones" />

    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-4 border-b">
                        <h2 class="text-lg font-semibold">Conversaciones activas</h2>
                    </div>
                    <ul role="list" class="divide-y divide-gray-200">
                        <!-- Enlace alrededor de cada conversación -->
                        <Link :href="route('chat.show', conv.id)" v-for="conv in conversations" :key="conv.id" class="block hover:bg-gray-50">
                            <li class="p-4 cursor-pointer flex items-start space-x-3">
                                <div class="flex-shrink-0">
                                    <div class="h-10 w-10 rounded-full bg-gray-300 flex items-center justify-center text-white font-bold">
                                        {{ conv.contact_name.charAt(0).toUpperCase() }}
                                    </div>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <div class="flex justify-between">
                                        <p class="text-sm font-medium text-gray-900 truncate">{{ conv.contact_name }}</p>
                                        <p class="text-xs text-gray-500">{{ conv.last_time }}</p>
                                    </div>
                                    <p class="text-sm text-gray-500 truncate">{{ conv.last_message || 'Sin mensajes' }}</p>
                                    <div class="flex items-center mt-1">
                                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full"
                                              :class="{
                                                  'bg-green-100 text-green-800': conv.estado === 'en_atencion',
                                                  'bg-yellow-100 text-yellow-800': conv.estado === 'pendiente',
                                                  'bg-blue-100 text-blue-800': conv.estado === 'bot'
                                              }">
                                            {{ conv.estado }}
                                        </span>
                                        <span v-if="conv.unread_count > 0"
                                              class="ml-2 bg-red-500 text-white text-xs font-bold px-2 py-0.5 rounded-full">
                                            {{ conv.unread_count }}
                                        </span>
                                    </div>
                                </div>
                            </li>
                        </Link>
                    </ul>
                    <div v-if="conversations.length === 0" class="p-4 text-center text-gray-500">
                        No hay conversaciones activas.
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>