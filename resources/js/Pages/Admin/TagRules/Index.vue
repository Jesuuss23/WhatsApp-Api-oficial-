<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    rules: Array,
    tags: Array,
});

const showModal = ref(false);
const editingRule = ref(null);
const form = useForm({
    tag_id: '',
    disparador: 'both',
    keywords: [{ palabra_clave: '', tipo_coincidencia: 'contains' }],
});

function openCreate() {
    editingRule.value = null;
    form.reset();
    form.keywords = [{ palabra_clave: '', tipo_coincidencia: 'contains' }];
    showModal.value = true;
}

function openEdit(rule) {
    editingRule.value = rule;
    form.tag_id = rule.tag_id;
    form.disparador = rule.disparador;
    form.keywords = rule.keywords.map(kw => ({
        palabra_clave: kw.palabra_clave,
        tipo_coincidencia: kw.tipo_coincidencia,
    }));
    showModal.value = true;
}

function closeModal() {
    showModal.value = false;
}

function addKeyword() {
    form.keywords.push({ palabra_clave: '', tipo_coincidencia: 'contains' });
}

function removeKeyword(index) {
    form.keywords.splice(index, 1);
}

function save() {
    if (editingRule.value) {
        form.put(route('admin.tag-rules.update', editingRule.value.id), {
            onSuccess: () => closeModal(),
        });
    } else {
        form.post(route('admin.tag-rules.store'), {
            onSuccess: () => closeModal(),
        });
    }
}

function deleteRule(id) {
    if (confirm('¿Eliminar regla?')) {
        router.delete(route('admin.tag-rules.destroy', id));
    }
}
</script>

<template>
    <Head title="Reglas de Etiquetado" />
    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-4 border-b flex justify-between items-center">
                        <h2 class="text-lg font-semibold">Reglas de Etiquetado Automático</h2>
                        <button @click="openCreate" class="bg-blue-500 text-white px-4 py-2 rounded text-sm">+ Nueva Regla</button>
                    </div>

                    <div v-if="rules.length === 0" class="p-8 text-center text-gray-500">
                        No hay reglas configuradas.
                    </div>

                    <div class="divide-y">
                        <div v-for="rule in rules" :key="rule.id" class="p-4 hover:bg-gray-50 flex justify-between items-start">
                            <div class="flex-1">
                                <div class="flex items-center gap-2 mb-2">
                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium text-white" :style="{ backgroundColor: rule.tag?.color_hex || '#ccc' }">
                                        {{ rule.tag?.nombre || 'Etiqueta' }}
                                    </span>
                                    <span class="text-xs text-gray-500">
                                        {{ rule.disparador === 'incoming' ? 'Solo entrantes' : rule.disparador === 'outgoing' ? 'Solo salientes' : 'Ambos' }}
                                    </span>
                                </div>
                                <div class="flex flex-wrap gap-1">
                                    <span v-for="kw in rule.keywords" :key="kw.id" class="px-2 py-0.5 bg-gray-100 rounded text-xs text-gray-700">
                                        {{ kw.palabra_clave }}
                                        <span class="text-gray-400">({{ kw.tipo_coincidencia === 'exact' ? 'exacta' : 'contiene' }})</span>
                                    </span>
                                </div>
                            </div>
                            <div class="flex gap-2 ml-4">
                                <button @click="openEdit(rule)" class="text-blue-600 hover:text-blue-800 text-sm">✏️</button>
                                <button @click="deleteRule(rule.id)" class="text-red-600 hover:text-red-800 text-sm">🗑️</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal crear/editar -->
        <div v-if="showModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg p-6 w-full max-w-lg max-h-[90vh] overflow-y-auto">
                <h3 class="text-lg font-semibold mb-4">{{ editingRule ? 'Editar' : 'Nueva' }} Regla</h3>
                
                <div class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Etiqueta</label>
                        <select v-model="form.tag_id" class="w-full border rounded px-3 py-2">
                            <option value="">Seleccionar etiqueta</option>
                            <option v-for="tag in tags" :key="tag.id" :value="tag.id">{{ tag.nombre }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Disparador</label>
                        <select v-model="form.disparador" class="w-full border rounded px-3 py-2">
                            <option value="incoming">Solo mensajes entrantes</option>
                            <option value="outgoing">Solo mensajes salientes</option>
                            <option value="both">Ambos</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Palabras clave</label>
                        <div v-for="(kw, index) in form.keywords" :key="index" class="flex gap-2 mb-2 items-start">
                            <input v-model="kw.palabra_clave" placeholder="Palabra o frase" class="flex-1 border rounded px-2 py-1 text-sm" />
                            <select v-model="kw.tipo_coincidencia" class="border rounded px-2 py-1 text-sm w-28">
                                <option value="contains">Contiene</option>
                                <option value="exact">Exacta</option>
                            </select>
                            <button @click="removeKeyword(index)" class="text-red-500 hover:text-red-700 text-sm px-1">✕</button>
                        </div>
                        <button @click="addKeyword" class="text-blue-600 text-sm hover:underline">+ Agregar palabra</button>
                    </div>
                </div>

                <div class="flex justify-end gap-2 mt-6">
                    <button @click="closeModal" class="px-4 py-2 bg-gray-200 rounded text-sm">Cancelar</button>
                    <button @click="save" class="px-4 py-2 bg-blue-500 text-white rounded text-sm">Guardar</button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>