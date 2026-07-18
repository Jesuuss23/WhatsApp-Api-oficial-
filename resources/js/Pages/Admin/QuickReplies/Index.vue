<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref, reactive, computed } from 'vue';
const categoriaFiltro = ref('');
const tipoFiltro = ref('todos');
const archivoSubTab = ref('documento');
const showLinkModal = ref(false);
const formLink = useForm({
    url: '',
});
const props = defineProps({
    categorias: Array,
    comandos: Array,
    archivos: Array,
    links: Array,
});

// Pestaña activa
const activeTab = ref('categorias');

// ---------- CATEGORÍAS ----------
const formCategoria = useForm({
    nombre: '',
    icono: '',
});
const editingCategoria = ref(null);

function openCreateCategoria() {
    editingCategoria.value = null;
    formCategoria.reset();
}
function openEditCategoria(cat) {
    editingCategoria.value = cat;
    formCategoria.nombre = cat.nombre;
    formCategoria.icono = cat.icono;
}
function saveCategoria() {
    if (editingCategoria.value) {
        formCategoria.put(route('admin.quick-replies.categories.update', editingCategoria.value.id));
    } else {
        formCategoria.post(route('admin.quick-replies.categories.store'));
    }
}
function deleteCategoria(id) {
    if (confirm('¿Eliminar categoría?')) {
        router.delete(route('admin.quick-replies.categories.destroy', id));
    }
}

// ---------- COMANDOS ----------
const formComando = useForm({
    atajo: '',
    titulo: '',
    mensaje: '',
    tipo: 'texto',
    category_id: '',
    archivo_id: null,
    link_id: null,
});
const editingComando = ref(null);
const showComandoModal = ref(false);

function openCreateComando() {
    editingComando.value = null;
    formComando.reset();
    formComando.tipo = 'texto';
    showComandoModal.value = true;
}
function openEditComando(cmd) {
    editingComando.value = cmd;
    formComando.atajo = cmd.atajo;
    formComando.titulo = cmd.titulo;
    formComando.mensaje = cmd.mensaje;
    formComando.tipo = cmd.tipo;
    formComando.category_id = cmd.category_id;
    formComando.archivo_id = cmd.archivo_id;
    showComandoModal.value = true;
}
function saveComando() {
    if (editingComando.value) {
        formComando.put(route('admin.quick-replies.update', editingComando.value.id));
    } else {
        formComando.post(route('admin.quick-replies.store'));
    }
}
function deleteComando(id) {
    if (confirm('¿Eliminar comando?')) {
        router.delete(route('admin.quick-replies.destroy', id));
    }
}
function closeComandoModal() {
    showComandoModal.value = false;
    editingComando.value = null;
}

// ---------- ARCHIVOS ----------
const formArchivo = useForm({
    file: null,
    tipo_archivo: 'documento',
});
const showArchivoModal = ref(false);

function openUploadArchivo(tipo) {
    formArchivo.reset();
    formArchivo.tipo_archivo = tipo;
    showArchivoModal.value = true;
}
function uploadArchivo() {
    formArchivo.post(route('admin.quick-replies.files.upload'), {
        onSuccess: () => showArchivoModal.value = false,
    });
}
function deleteArchivo(id) {
    if (confirm('¿Eliminar archivo?')) {
        router.delete(route('admin.quick-replies.files.destroy', id));
    }
}

const comandosFiltrados = computed(() => {
    let cmds = props.comandos;
    
    if (categoriaFiltro.value) {
        cmds = cmds.filter(c => c.category_id == categoriaFiltro.value);
    }
    if (tipoFiltro.value !== 'todos') {
        cmds = cmds.filter(c => c.tipo === tipoFiltro.value);
    }
    
    // Agrupar por categoría
    const grouped = {};
    cmds.forEach(cmd => {
        const catNombre = cmd.category ? cmd.category.nombre : 'Sin categoría';
        if (!grouped[catNombre]) {
            grouped[catNombre] = [];
        }
        grouped[catNombre].push(cmd);
    });
    
    return grouped;
});
function openLinkModal() {
    formLink.reset();
    showLinkModal.value = true;
}

function saveLink() {
    formLink.post(route('admin.quick-replies.links.store'), {
        onSuccess: () => showLinkModal.value = false,
    });
}

function deleteLink(id) {
    if (confirm('¿Eliminar link?')) {
        router.delete(route('admin.quick-replies.links.destroy', id));
    }
}
</script>

<template>
    <Head title="Comandos Rápidos" />

    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <!-- Pestañas -->
                    <div class="border-b px-4 py-3 flex gap-4">
                        <button @click="activeTab = 'categorias'"
                            :class="activeTab === 'categorias' ? 'border-b-2 border-blue-500 text-blue-600 font-semibold' : 'text-gray-500'"
                            class="pb-1">📁 Categorías</button>
                        <button @click="activeTab = 'comandos'"
                            :class="activeTab === 'comandos' ? 'border-b-2 border-blue-500 text-blue-600 font-semibold' : 'text-gray-500'"
                            class="pb-1">💬 Comandos</button>
                        <button @click="activeTab = 'archivos'"
                            :class="activeTab === 'archivos' ? 'border-b-2 border-blue-500 text-blue-600 font-semibold' : 'text-gray-500'"
                            class="pb-1">📄 Archivos</button>
                    </div>

                    <!-- CONTENIDO CATEGORÍAS -->
                    <div v-if="activeTab === 'categorias'" class="p-4">
                        <div class="flex justify-between items-center mb-3">
                            <h3 class="font-semibold text-lg">Categorías</h3>
                            <button @click="openCreateCategoria"
                                class="bg-blue-500 text-white px-4 py-2 rounded text-sm">+ Agregar categoría</button>
                        </div>
                        <!-- Formulario crear/editar -->
                        <div class="bg-gray-50 p-4 rounded mb-4">
                            <input v-model="formCategoria.nombre" placeholder="Nombre" class="border rounded px-3 py-2 mr-2" />
                            <input v-model="formCategoria.icono" placeholder="Icono (emoji)" class="border rounded px-3 py-2 mr-2" />
                            <button @click="saveCategoria" class="bg-green-500 text-white px-4 py-2 rounded">
                                {{ editingCategoria ? 'Actualizar' : 'Agregar' }}
                            </button>
                            <button v-if="editingCategoria" @click="editingCategoria = null; formCategoria.reset()"
                                class="ml-2 text-sm text-gray-500">Cancelar</button>
                        </div>
                        <!-- Lista -->
                        <div class="space-y-2">
                            <div v-for="cat in categorias" :key="cat.id" class="flex justify-between items-center border p-3 rounded">
                                <div>
                                    <span v-if="cat.icono" class="mr-1">{{ cat.icono }}</span>
                                    <span>{{ cat.nombre }}</span>
                                    <span class="text-xs text-gray-500 ml-2">({{ cat.quick_replies_count }} comandos)</span>
                                </div>
                                <div class="flex gap-2">
                                    <button @click="openEditCategoria(cat)" class="text-blue-600 text-sm">✏️</button>
                                    <button @click="deleteCategoria(cat.id)" class="text-red-600 text-sm">🗑️</button>
                                </div>
                            </div>
                        </div>
                    </div>

            <!-- CONTENIDO COMANDOS -->
            <div v-if="activeTab === 'comandos'" class="p-4">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="font-semibold text-lg">Comandos</h3>
                    <button @click="openCreateComando" class="bg-blue-500 text-white px-4 py-2 rounded text-sm">+ Nuevo Comando</button>
                </div>

                <!-- Filtros -->
                <div class="flex gap-4 mb-4">
                    <select v-model="categoriaFiltro" class="border rounded px-3 py-2 text-sm">
                        <option value="">Todas las categorías</option>
                        <option v-for="cat in categorias" :key="cat.id" :value="cat.id">{{ cat.nombre }}</option>
                    </select>
                    <select v-model="tipoFiltro" class="border rounded px-3 py-2 text-sm">
                        <option value="todos">Todos los tipos</option>
                        <option value="texto">📝 Texto</option>
                        <option value="imagen">🖼️ Imagen</option>
                        <option value="documento">📄 Documento</option>
                        <option value="link">🔗 Link</option>
                    </select>
                </div>

                <!-- Lista de comandos agrupados por categoría -->
                <div v-for="(cmds, categoria) in comandosFiltrados" :key="categoria" class="mb-6">
                    <h4 class="text-md font-semibold text-gray-700 mb-2 border-b pb-1">{{ categoria }}</h4>
                    <div class="space-y-2">
                        <div v-for="cmd in cmds" :key="cmd.id" class="border rounded p-3 flex justify-between items-start bg-gray-50 hover:bg-gray-100 transition">
                            <div class="flex-1">
                                <div class="flex items-center gap-2">
                                    <span class="font-mono text-blue-700">{{ cmd.atajo }}</span>
                                    <span class="text-xs px-2 py-0.5 rounded-full bg-gray-200 text-gray-600">
                                        {{ cmd.tipo === 'texto' ? '📝 Texto' : cmd.tipo === 'imagen' ? '🖼️ Imagen' : '📄 Documento' }}
                                    </span>
                                </div>
                                <p class="font-medium text-gray-800 mt-1">{{ cmd.titulo }}</p>
                                <p class="text-sm text-gray-600">{{ cmd.mensaje }}</p>
                                <div v-if="cmd.archivo" class="text-xs text-gray-500 mt-1">
                                    📎 Archivo: {{ cmd.archivo.nombre_original }}
                                </div>
                            </div>
                            <div class="flex gap-2 ml-4">
                                <button @click="openEditComando(cmd)" class="text-blue-600 hover:text-blue-800">✏️</button>
                                <button @click="deleteComando(cmd.id)" class="text-red-600 hover:text-red-800">🗑️</button>
                            </div>
                        </div>
                    </div>
                </div>
                <div v-if="Object.keys(comandosFiltrados).length === 0" class="text-center text-gray-500 py-8">
                    No se encontraron comandos con los filtros actuales.
                </div>

                        <!-- Modal comando -->
                        <div v-if="showComandoModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                            <div class="bg-white rounded-lg p-6 w-full max-w-lg">
                                <h3 class="text-lg font-semibold mb-4">{{ editingComando ? 'Editar' : 'Nuevo' }} Comando</h3>
                                <div class="space-y-3">
                                    <select v-model="formComando.category_id" class="w-full border rounded px-3 py-2">
                                        <option value="">Seleccionar categoría</option>
                                        <option v-for="cat in categorias" :key="cat.id" :value="cat.id">{{ cat.nombre }}</option>
                                    </select>
                                    <select v-model="formComando.tipo" class="w-full border rounded px-3 py-2">
                                        <option value="texto">Texto</option>
                                        <option value="imagen">Imagen</option>
                                        <option value="documento">Documento</option>
                                        <option value="link">Link</option>
                                    </select>
                                    <input v-model="formComando.atajo" placeholder="/comando" class="w-full border rounded px-3 py-2" />
                                    <input v-model="formComando.titulo" placeholder="Título visible" class="w-full border rounded px-3 py-2" />
                                    <textarea v-model="formComando.mensaje" placeholder="Mensaje" class="w-full border rounded px-3 py-2" rows="3"></textarea>
                                    <!-- Selector de archivo: solo para imagen/documento -->
                                    <div v-if="formComando.tipo === 'imagen' || formComando.tipo === 'documento'">
                                        <select v-model="formComando.archivo_id" class="w-full border rounded px-3 py-2">
                                            <option :value="null">Seleccionar archivo</option>
                                            <option v-for="arch in archivos.filter(a => a.tipo_archivo === formComando.tipo)" :key="arch.id" :value="arch.id">
                                                {{ arch.nombre_original }}
                                            </option>
                                        </select>
                                    </div>

                                    <!-- Selector de link: solo para tipo link -->
                                    <div v-if="formComando.tipo === 'link'">
                                        <select v-model="formComando.link_id" class="w-full border rounded px-3 py-2">
                                            <option :value="null">Seleccionar link</option>
                                            <option v-for="link in links" :key="link.id" :value="link.id">
                                                {{ link.titulo }} ({{ link.url }})
                                            </option>
                                        </select>
                                    </div>
                                </div>
                                <div class="flex justify-end gap-2 mt-4">
                                    <button @click="closeComandoModal" class="px-4 py-2 bg-gray-200 rounded">Cancelar</button>
                                    <button @click="saveComando(); closeComandoModal()" class="px-4 py-2 bg-blue-500 text-white rounded">Guardar</button>
                                </div>
                            </div>
                        </div>
                    </div>
            <!-- CONTENIDO ARCHIVOS -->
            <div v-if="activeTab === 'archivos'" class="p-4">
                <div class="flex justify-between items-center mb-3">
                    <h3 class="font-semibold text-lg">Archivos para comandos</h3>
                    <div class="flex gap-2">
                        <button @click="openUploadArchivo('documento')" class="bg-gray-200 px-3 py-1 rounded text-sm">+ Subir Documento</button>
                        <button @click="openUploadArchivo('imagen')" class="bg-gray-200 px-3 py-1 rounded text-sm">+ Subir Imagen</button>
                        <button @click="showLinkModal = true" class="bg-gray-200 px-3 py-1 rounded text-sm">+ Agregar Link</button>
                    </div>
                </div>

                <!-- Subpestañas -->
                <div class="flex space-x-4 border-b mb-4">
                    <button @click="archivoSubTab = 'documento'" :class="archivoSubTab === 'documento' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'" class="pb-1">📄 Documentos</button>
                    <button @click="archivoSubTab = 'imagen'" :class="archivoSubTab === 'imagen' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'" class="pb-1">🖼️ Imágenes</button>
                    <button @click="archivoSubTab = 'link'" :class="archivoSubTab === 'link' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'" class="pb-1">🔗 Links</button>
                </div>

                <!-- Documentos -->
                <div v-if="archivoSubTab === 'documento'" class="grid grid-cols-3 gap-3">
                    <div v-for="arch in archivos.filter(a => a.tipo_archivo === 'documento')" :key="arch.id" class="border rounded p-2 text-center">
                        <span class="text-4xl">📄</span>
                        <p class="text-xs truncate">{{ arch.nombre_original }}</p>
                        <button @click="deleteArchivo(arch.id)" class="text-red-500 text-sm mt-1">Eliminar</button>
                    </div>
                </div>

                <!-- Imágenes -->
                <div v-if="archivoSubTab === 'imagen'" class="grid grid-cols-3 gap-3">
                    <div v-for="arch in archivos.filter(a => a.tipo_archivo === 'imagen')" :key="arch.id" class="border rounded p-2 text-center">
                        <img :src="'/storage/' + arch.ruta_archivo" class="h-20 mx-auto object-cover" />
                        <p class="text-xs truncate">{{ arch.nombre_original }}</p>
                        <button @click="deleteArchivo(arch.id)" class="text-red-500 text-sm mt-1">Eliminar</button>
                    </div>
                </div>

                <!-- Links -->
                <div v-if="archivoSubTab === 'link'" class="grid grid-cols-2 gap-3">
                    <div v-for="link in links" :key="link.id" class="border rounded p-3">
                        <div v-if="link.imagen" class="h-24 overflow-hidden">
                            <img :src="link.imagen" class="w-full h-full object-cover rounded" />
                        </div>
                        <div v-else class="h-24 bg-gray-100 flex items-center justify-center text-gray-400 text-sm">Sin vista previa</div>
                        <p class="font-medium text-sm mt-1 truncate">{{ link.titulo }}</p>
                        <p class="text-xs text-gray-500 truncate">{{ link.url }}</p>
                        <button @click="deleteLink(link.id)" class="text-red-500 text-sm mt-1">Eliminar</button>
                    </div>
                </div>

                        <!-- Modal subir archivo -->
                        <div v-if="showArchivoModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                            <div class="bg-white rounded-lg p-6 w-full max-w-sm">
                                <h3 class="text-lg font-semibold mb-4">Subir archivo</h3>
                                <input type="file" @input="formArchivo.file = $event.target.files[0]" class="w-full border rounded px-3 py-2" />
                                <div class="flex justify-end gap-2 mt-4">
                                    <button @click="showArchivoModal = false" class="px-4 py-2 bg-gray-200 rounded">Cancelar</button>
                                    <button @click="uploadArchivo" class="px-4 py-2 bg-blue-500 text-white rounded">Subir</button>
                                </div>
                            </div>
                        </div>
                <!-- Modal para agregar link -->
                <div v-if="showLinkModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                    <div class="bg-white rounded-lg p-6 w-full max-w-md">
                        <h3 class="text-lg font-semibold mb-4">Agregar Link</h3>
                        <input v-model="formLink.url" type="url" placeholder="https://..." class="w-full border rounded px-3 py-2 mb-4" />
                        <div class="flex justify-end gap-2">
                            <button @click="showLinkModal = false" class="px-4 py-2 bg-gray-200 rounded">Cancelar</button>
                            <button @click="saveLink" class="px-4 py-2 bg-blue-500 text-white rounded">Guardar</button>
                        </div>
                    </div>
                </div>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>