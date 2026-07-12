<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    tag: Object,
    contacts: Array,
});
</script>

<template>
    <Head :title="tag.nombre" />

    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-4 border-b flex items-center space-x-3">
                        <Link :href="route('tags.index')" class="text-blue-600 hover:underline text-sm">
                            &larr; Volver a etiquetas
                        </Link>
                        <span class="h-4 w-4 rounded-full" :style="{ backgroundColor: tag.color_hex }"></span>
                        <h2 class="text-lg font-semibold">{{ tag.nombre }}</h2>
                        <span class="text-sm text-gray-500">({{ contacts.length }} contactos)</span>
                    </div>

                    <ul class="divide-y divide-gray-200">
                        <li v-for="contact in contacts" :key="contact.id" class="p-4 hover:bg-gray-50">
                            <Link :href="contact.conversacion_id
                                    ? route('chat.show', contact.conversacion_id)
                                    : route('chat.index')"
                                  class="flex items-center space-x-3">
                                <div class="h-10 w-10 rounded-full bg-gray-300 flex items-center justify-center text-white font-bold">
                                    {{ contact.nombre_whatsapp?.charAt(0)?.toUpperCase() || '?' }}
                                </div>
                                <div>
                                    <p class="text-sm font-medium text-gray-900">{{ contact.nombre_whatsapp }}</p>
                                    <p class="text-xs text-gray-500">{{ contact.whatsapp_id }}</p>
                                </div>
                            </Link>
                        </li>
                    </ul>
                    <div v-if="contacts.length === 0" class="p-4 text-center text-gray-500">
                        No hay contactos con esta etiqueta.
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>