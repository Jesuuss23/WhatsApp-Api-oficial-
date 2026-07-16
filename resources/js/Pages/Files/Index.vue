<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { ref, reactive } from 'vue';
import ForwardModal from '@/Components/SendFileModal.vue';

const props = defineProps({
    files: Array,
    filters: Object,
});

const filtros = reactive({
    tipo: props.filters.tipo || 'image',
    search: props.filters.search || '',
    fecha: props.filters.fecha || '',
});

const selectedFiles = ref([]);
const previewFile = ref(null);
const showForwardModal = ref(false);
const forwardFile = ref(null);

const tabs = ['image', 'video', 'audio', 'document', 'sticker'];

function setTipo(tipo) {
    filtros.tipo = tipo;
    router.get(route('files.index'), {
        tipo: filtros.tipo,
        search: filtros.search || null,
        fecha: filtros.fecha || null,
    }, { preserveState: true, replace: true });
}

let searchTimeout;
function doSearch() {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => {
        router.get(route('files.index'), {
            tipo: filtros.tipo,
            search: filtros.search || null,
            fecha: filtros.fecha || null,
        }, { preserveState: true, replace: true });
    }, 300);
}

function setFecha(e) {
    filtros.fecha = e.target.value;
    router.get(route('files.index'), {
        tipo: filtros.tipo,
        search: filtros.search || null,
        fecha: filtros.fecha || null,
    }, { preserveState: true, replace: true });
}

function toggleSelect(fileId) {
    const index = selectedFiles.value.indexOf(fileId);
    if (index > -1) selectedFiles.value.splice(index, 1);
    else selectedFiles.value.push(fileId);
}

function selectAll() {
    if (selectedFiles.value.length === props.files.length) selectedFiles.value = [];
    else selectedFiles.value = props.files.map(f => f.id);
}

async function deleteSelected() {
    if (!selectedFiles.value.length) return;
    if (!confirm(`¿Eliminar ${selectedFiles.value.length} archivo(s)?`)) return;
    await fetch(route('files.destroy'), {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({ ids: selectedFiles.value }),
    });
    selectedFiles.value = [];
    router.reload({ preserveState: true });
}

function openPreview(file) {
    previewFile.value = file;
}

function openForward(file) {
    forwardFile.value = file;
    showForwardModal.value = true;
}

function getFileIcon(tipo) {
    return { image: '🖼️', video: '🎬', audio: '🎵', document: '📄', sticker: '🌟' }[tipo] || '📁';
}
</script>

<template>
    <Head title="Archivos" />
    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white shadow-sm rounded-lg">
                    <!-- Pestañas -->
                    <div class="p-4 border-b">
                        <h2 class="text-lg font-semibold mb-3">Archivos del Sistema</h2>
                        <div class="flex space-x-2 flex-wrap gap-2">
                            <button v-for="tab in tabs" :key="tab" @click="setTipo(tab)"
                                :class="filtros.tipo === tab ? 'bg-blue-500 text-white' : 'bg-gray-200'"
                                class="px-3 py-1 rounded-full text-sm capitalize">
                                {{ tab === 'image' ? 'Imágenes' : tab === 'video' ? 'Videos' : tab === 'audio' ? 'Audios' : tab === 'document' ? 'Documentos' : 'Stickers' }}
                            </button>
                        </div>
                    </div>

                    <!-- Filtros y acciones -->
                    <div class="p-4 border-b flex flex-wrap gap-3 items-center">
                        <input v-model="filtros.search" @input="doSearch" placeholder="Buscar..."
                            class="border rounded px-3 py-2 text-sm flex-1" />
                        <input type="date" v-model="filtros.fecha" @change="setFecha"
                            class="border rounded px-3 py-2 text-sm" />
                        <button @click="selectAll"
                            class="text-sm bg-gray-100 hover:bg-gray-200 px-3 py-2 rounded">
                            {{ selectedFiles.length === files.length ? 'Deseleccionar todo' : 'Seleccionar todo' }}
                        </button>
                        <button @click="deleteSelected" :disabled="!selectedFiles.length"
                            class="text-sm bg-red-500 text-white px-4 py-2 rounded hover:bg-red-600 disabled:opacity-50">
                            Eliminar ({{ selectedFiles.length }})
                        </button>
                    </div>

                    <!-- Grid -->
                    <div class="p-4 grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-4">
                        <div v-for="file in files" :key="file.id"
                            @click="toggleSelect(file.id)"
                            :class="['relative group cursor-pointer rounded-lg border-2 transition', selectedFiles.includes(file.id) ? 'border-blue-500 bg-blue-50' : 'border-transparent hover:border-gray-300']">
                            <div class="aspect-square bg-gray-100 flex items-center justify-center rounded-t-lg overflow-hidden">
                                <img v-if="file.tipo === 'image' || file.tipo === 'sticker'" :src="file.url" class="w-full h-full object-cover" />
                                <video v-else-if="file.tipo === 'video'" :src="file.url" class="w-full h-full object-cover" controlsList="nodownload" disablePictureInPicture></video>
                                <div v-else class="text-4xl">{{ getFileIcon(file.tipo) }}</div>
                            </div>
                            <div class="p-2">
                                <p class="text-xs font-medium text-gray-700 truncate">{{ file.nombre_original }}</p>
                                <p class="text-xs text-gray-500">{{ file.fecha }}</p>
                            </div>
                            <div class="absolute top-2 right-2 hidden group-hover:flex gap-1">
                                <button @click.stop="openPreview(file)" class="bg-white rounded-full p-1 shadow text-xs">🔍</button>
                                <button @click.stop="openForward(file)" class="bg-white rounded-full p-1 shadow text-xs">↩️</button>
                            </div>
                        </div>
                    </div>
                    <div v-if="files.length === 0" class="p-8 text-center text-gray-500">No se encontraron archivos.</div>
                </div>
            </div>
        </div>

        <!-- Modal vista previa -->
        <div v-if="previewFile" class="fixed inset-0 bg-black bg-opacity-70 flex items-center justify-center z-50 p-4" @click.self="previewFile = null">
            <div class="bg-white rounded-lg max-w-2xl w-full max-h-[90vh] overflow-auto">
                <div class="flex justify-between items-center p-3 border-b">
                    <span class="text-sm font-medium truncate">{{ previewFile.nombre_original }}</span>
                    <button @click="previewFile = null" class="text-xl">&times;</button>
                </div>
                <div class="p-4 flex justify-center">
                    <img v-if="previewFile.tipo === 'image' || previewFile.tipo === 'sticker'" :src="previewFile.url" class="max-h-[70vh] max-w-full" />
                    <video v-else-if="previewFile.tipo === 'video'" :src="previewFile.url" controls class="max-h-[70vh] max-w-full"></video>
                    <audio v-else-if="previewFile.tipo === 'audio'" :src="previewFile.url" controls class="w-full"></audio>
                    <div v-else class="text-center">
                        <span class="text-6xl">📄</span>
                        <p class="mt-2">Vista previa no disponible</p>
                        <a :href="previewFile.url" target="_blank" class="text-blue-600 underline text-sm">Descargar</a>
                    </div>
                </div>
            </div>
        </div>

        <ForwardModal v-if="showForwardModal" :file="forwardFile" @close="showForwardModal = false" />
    </AuthenticatedLayout>
</template>