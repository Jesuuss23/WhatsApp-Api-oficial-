<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    tags: Array,
});

const showCreateModal = ref(false);
const editingTag = ref(null);

const form = useForm({
    nombre: '',
    color_hex: '#CCCCCC',
});

const colorOptions = ['#FFD700', '#3498DB', '#E74C3C', '#2ECC71', '#9B59B6', '#F39C12', '#1ABC9C', '#E67E22'];

function openCreateModal() {
    editingTag.value = null;
    form.reset();
    showCreateModal.value = true;
}
function openEditModal(tag) {
    editingTag.value = tag;
    form.nombre = tag.nombre;
    form.color_hex = tag.color_hex;
    showCreateModal.value = true;
}

function closeModal() {
    showCreateModal.value = false;
    editingTag.value = null;
    form.reset();
}

function submit() {
    if (editingTag.value) {
        form.put(route('tags.update', editingTag.value.id), {
            onSuccess: closeModal,
        });
    } else {
        form.post(route('tags.store'), {
            onSuccess: closeModal,
        });
    }
}

function deleteTag(id) {
    if (confirm('¿Eliminar esta etiqueta?')) {
        router.delete(route('tags.destroy', id));
    }
}
</script>

<template>
    <Head title="Etiquetas" />

    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-4 border-b flex justify-between items-center">
                        <h2 class="text-lg font-semibold">Etiquetas</h2>
                        <button @click="openCreateModal"
                                class="bg-blue-500 text-white px-4 py-2 rounded hover:bg-blue-600 text-sm">
                            + Nueva etiqueta
                        </button>
                    </div>

                    <!-- Lista de etiquetas -->
                    <div class="p-4">
                        <div v-if="tags.length === 0" class="text-center text-gray-500 py-8">
                            No hay etiquetas creadas.
                        </div>
                        <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                            <Link v-for="tag in tags" :key="tag.id"
                                  :href="route('tags.show', tag.id)"
                                  class="block p-4 border rounded-lg hover:shadow-md transition-shadow relative group">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center space-x-3">
                                        <span class="h-4 w-4 rounded-full" :style="{ backgroundColor: tag.color_hex }"></span>
                                        <span class="font-medium text-gray-900">{{ tag.nombre }}</span>
                                    </div>
                                    <span class="text-sm text-gray-500">{{ tag.contacts_count }} contactos</span>
                                </div>
                                <!-- Botones de editar/eliminar -->
                                <div class="absolute top-2 right-2 hidden group-hover:flex space-x-1">
                                    <button @click.prevent.stop="openEditModal(tag)"
                                            class="text-xs bg-gray-100 hover:bg-gray-200 px-2 py-1 rounded">
                                        ✏️
                                    </button>
                                    <button @click.prevent.stop="deleteTag(tag.id)"
                                            class="text-xs bg-red-100 hover:bg-red-200 px-2 py-1 rounded">
                                        🗑️
                                    </button>
                                </div>
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal para crear/editar -->
        <div v-if="showCreateModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg p-6 w-full max-w-md">
                <h3 class="text-lg font-semibold mb-4">{{ editingTag ? 'Editar' : 'Nueva' }} etiqueta</h3>
                <form @submit.prevent="submit" class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Nombre</label>
                        <input v-model="form.nombre" type="text" required
                               class="mt-1 block w-full border rounded px-3 py-2" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">Color</label>
                        <div class="flex flex-wrap gap-2">
                            <button v-for="color in colorOptions" :key="color"
                                    type="button"
                                    @click="form.color_hex = color"
                                    class="h-8 w-8 rounded-full border-2"
                                    :class="form.color_hex === color ? 'border-gray-900' : 'border-gray-300'"
                                    :style="{ backgroundColor: color }">
                            </button>
                        </div>
                        <input v-model="form.color_hex" type="color"
                               class="mt-2 h-8 w-20 border rounded" />
                    </div>
                    <div class="flex justify-end space-x-2">
                        <button type="button" @click="closeModal"
                                class="px-4 py-2 text-sm bg-gray-200 rounded hover:bg-gray-300">
                            Cancelar
                        </button>
                        <button type="submit"
                                class="px-4 py-2 text-sm bg-blue-500 text-white rounded hover:bg-blue-600">
                            {{ editingTag ? 'Actualizar' : 'Crear' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>