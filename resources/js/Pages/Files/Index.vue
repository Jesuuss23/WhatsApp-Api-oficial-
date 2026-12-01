<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import axios from 'axios';
import { router } from '@inertiajs/vue3';
import { ref, reactive } from 'vue';
import { Download, Eye, FileAudio, FileText, FolderOpen, Search, Send, Sticker, Trash2, Check } from 'lucide-vue-next';
import ForwardModal from '@/Components/SendFileModal.vue';
import { PageHeader, UiButton, UiCard, UiEmpty, UiInput, UiModal, UiTabs } from '@/Components/ui';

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

const tabs = [
    { value: 'image', label: 'Imágenes' },
    { value: 'video', label: 'Videos' },
    { value: 'audio', label: 'Audios' },
    { value: 'document', label: 'Documentos' },
    { value: 'sticker', label: 'Stickers' },
];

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

function setFecha() {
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
    await axios.post(route('files.destroy'), { ids: selectedFiles.value });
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
    return { audio: FileAudio, document: FileText, sticker: Sticker }[tipo] || FolderOpen;
}
</script>

<template>
    <AuthenticatedLayout title="Archivos">
        <PageHeader title="Archivos" description="Todo lo que se envió y recibió por WhatsApp. Reenvía o limpia lo que ya no necesitas.">
            <UiButton variant="danger-soft" :icon="Trash2" :disabled="!selectedFiles.length" @click="deleteSelected">Eliminar ({{ selectedFiles.length }})</UiButton>
        </PageHeader>

        <UiCard :padded="false">
            <div class="space-y-3 border-b border-line p-4">
                <UiTabs :model-value="filtros.tipo" :options="tabs" @update:model-value="setTipo" />
                <div class="flex flex-wrap items-center gap-2">
                    <UiInput v-model="filtros.search" :icon="Search" placeholder="Buscar por nombre…" class="min-w-[12rem] flex-1" @input="doSearch" />
                    <input v-model="filtros.fecha" type="date" class="ui-input w-auto" aria-label="Fecha" @change="setFecha" />
                    <UiButton v-if="files.length" variant="ghost" @click="selectAll">{{ selectedFiles.length === files.length ? 'Quitar selección' : 'Seleccionar todo' }}</UiButton>
                </div>
            </div>

            <UiEmpty v-if="!files.length" :icon="FolderOpen" title="No se encontraron archivos" description="Prueba con otro tipo o quita los filtros." />
            <div v-else class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5">
                <div
                    v-for="file in files"
                    :key="file.id"
                    role="checkbox"
                    tabindex="0"
                    :aria-checked="selectedFiles.includes(file.id)"
                    :class="['group relative cursor-pointer overflow-hidden rounded-lg border bg-surface transition', selectedFiles.includes(file.id) ? 'border-primary ring-2 ring-primary/30' : 'border-line hover:border-line-strong']"
                    @click="toggleSelect(file.id)"
                    @keydown.space.prevent="toggleSelect(file.id)"
                >
                    <div class="flex aspect-square items-center justify-center overflow-hidden bg-subtle">
                        <img v-if="file.tipo === 'image' || file.tipo === 'sticker'" :src="file.url" :alt="file.nombre_original" loading="lazy" class="h-full w-full object-cover" />
                        <video v-else-if="file.tipo === 'video'" :src="file.url" preload="metadata" class="h-full w-full object-cover" controlsList="nodownload" disablePictureInPicture></video>
                        <component :is="getFileIcon(file.tipo)" v-else class="h-10 w-10 text-fg-subtle" />
                    </div>
                    <div class="p-2">
                        <p class="truncate text-xs font-medium text-fg">{{ file.nombre_original }}</p>
                        <p class="text-2xs text-fg-subtle">{{ file.fecha }}</p>
                    </div>
                    <span v-if="selectedFiles.includes(file.id)" class="absolute left-2 top-2 inline-flex h-5 w-5 items-center justify-center rounded-full bg-primary text-primary-fg"><Check class="h-3 w-3" /></span>
                    <div class="absolute right-2 top-2 flex gap-1 opacity-0 transition group-hover:opacity-100 group-focus-within:opacity-100">
                        <UiButton size="xs" icon-only :icon="Eye" aria-label="Ver" @click.stop="openPreview(file)" />
                        <UiButton size="xs" icon-only :icon="Send" aria-label="Enviar a un chat" @click.stop="openForward(file)" />
                    </div>
                </div>
            </div>
        </UiCard>

        <UiModal :show="!!previewFile" :title="previewFile?.nombre_original" size="lg" @close="previewFile = null">
            <div v-if="previewFile" class="flex justify-center">
                <img v-if="previewFile.tipo === 'image' || previewFile.tipo === 'sticker'" :src="previewFile.url" :alt="previewFile.nombre_original" class="max-h-[70vh] max-w-full rounded-lg" />
                <video v-else-if="previewFile.tipo === 'video'" :src="previewFile.url" controls class="max-h-[70vh] max-w-full rounded-lg"></video>
                <audio v-else-if="previewFile.tipo === 'audio'" :src="previewFile.url" controls class="w-full"></audio>
                <UiEmpty v-else :icon="FileText" title="Vista previa no disponible" compact>
                    <UiButton :href="previewFile.url" external :icon="Download">Descargar</UiButton>
                </UiEmpty>
            </div>
        </UiModal>

        <ForwardModal v-if="showForwardModal" :file="forwardFile" @close="showForwardModal = false" />
    </AuthenticatedLayout>
</template>
