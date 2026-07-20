<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({
    tags: Array,
});

const form = useForm({
    tag_ids: [],
    desde: '',
    hasta: '',
    estado_conversacion: '',
});

function buildDownloadLink() {
    const params = new URLSearchParams();
    if (form.tag_ids.length) {
        form.tag_ids.forEach(id => params.append('tag_ids[]', id));
    }
    if (form.desde) params.set('desde', form.desde);
    if (form.hasta) params.set('hasta', form.hasta);
    if (form.estado_conversacion) params.set('estado_conversacion', form.estado_conversacion);

    window.location.href = route('admin.exports.download') + '?' + params.toString();
}
</script>

<template>
    <Head title="Exportar Contactos" />
    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-4xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white shadow-sm rounded-lg p-6">
                    <h2 class="text-lg font-semibold mb-4">Exportar Contactos a Excel</h2>

                    <div class="space-y-4">
                        <!-- Etiquetas -->
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Filtrar por etiquetas</label>
                            <div class="flex flex-wrap gap-3">
                                <label v-for="tag in tags" :key="tag.id" class="flex items-center space-x-2">
                                    <input type="checkbox" :value="tag.id" v-model="form.tag_ids" class="rounded" />
                                    <span class="text-sm">{{ tag.nombre }}</span>
                                </label>
                            </div>
                        </div>

                        <!-- Rango de fechas -->
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Desde (últ. mensaje)</label>
                                <input type="date" v-model="form.desde" class="w-full border rounded px-3 py-2 text-sm" />
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Hasta</label>
                                <input type="date" v-model="form.hasta" class="w-full border rounded px-3 py-2 text-sm" />
                            </div>
                        </div>

                        <!-- Estado de conversación -->
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Estado de conversación</label>
                            <select v-model="form.estado_conversacion" class="w-full border rounded px-3 py-2 text-sm">
                                <option value="">Todos</option>
                                <option value="bot">Bot</option>
                                <option value="en_atencion">En atención</option>
                                <option value="pendiente">Pendiente</option>
                                <option value="cerrada">Cerrada</option>
                            </select>
                        </div>

                    <button @click="buildDownloadLink" class="bg-blue-500 text-white px-6 py-2 rounded hover:bg-blue-600 text-sm">
                        📥 Descargar Excel
                    </button>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>