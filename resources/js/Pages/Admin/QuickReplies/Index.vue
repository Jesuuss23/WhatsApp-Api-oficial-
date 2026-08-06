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
        <div class="py-6 sm:py-8 bg-gray-50/50 min-h-screen">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                
                <!-- Contenedor Principal -->
                <div class="bg-white overflow-hidden shadow-2xs sm:rounded-2xl border border-gray-100">
                    
                    <!-- Pestañas Principales -->
                    <div class="border-b border-gray-100 p-3 sm:p-4 bg-gray-50/50 overflow-x-auto scrollbar-none">
                        <div class="flex items-center space-x-1.5 min-w-max text-xs font-bold">
                            <button @click="activeTab = 'categorias'"
                                :class="[
                                    'px-4 py-2.5 rounded-xl transition-all flex items-center gap-2',
                                    activeTab === 'categorias' ? 'bg-blue-600 text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'
                                ]">
                                <span>📁</span> <span>Categorías</span>
                            </button>
                            <button @click="activeTab = 'comandos'"
                                :class="[
                                    'px-4 py-2.5 rounded-xl transition-all flex items-center gap-2',
                                    activeTab === 'comandos' ? 'bg-blue-600 text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'
                                ]">
                                <span>⚡</span> <span>Comandos</span>
                            </button>
                            <button @click="activeTab = 'archivos'"
                                :class="[
                                    'px-4 py-2.5 rounded-xl transition-all flex items-center gap-2',
                                    activeTab === 'archivos' ? 'bg-blue-600 text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-100'
                                ]">
                                <span>📄</span> <span>Archivos y Links</span>
                            </button>
                        </div>
                    </div>

                    <!-- ========================================== -->
                    <!-- CONTENIDO CATEGORÍAS                       -->
                    <!-- ========================================== -->
                    <div v-if="activeTab === 'categorias'" class="p-4 sm:p-6 space-y-5">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-3">
                            <div>
                                <h3 class="font-bold text-base text-gray-900">Categorías de Comandos</h3>
                                <p class="text-xs text-gray-500">Organiza tus respuestas rápidas por temas para encontrarlas más fácil</p>
                            </div>
                            <button @click="openCreateCategoria"
                                class="w-full sm:w-auto bg-blue-600 hover:bg-blue-700 text-white font-bold px-4 py-2 rounded-xl text-xs transition shadow-2xs">
                                + Agregar categoría
                            </button>
                        </div>

                        <!-- Formulario crear/editar categoría -->
                        <div class="bg-gray-50/80 p-4 rounded-2xl border border-gray-200/80 flex flex-col sm:flex-row items-center gap-2 text-xs">
                            <input v-model="formCategoria.nombre" placeholder="Nombre de categoría" class="w-full sm:w-auto flex-1 border border-gray-200 rounded-xl px-3 py-2 bg-white focus:ring-2 focus:ring-blue-500/20" />
                            <input v-model="formCategoria.icono" placeholder="Icono (emoji ej: 🥩)" class="w-full sm:w-32 border border-gray-200 rounded-xl px-3 py-2 bg-white focus:ring-2 focus:ring-blue-500/20" />
                            
                            <div class="flex items-center gap-2 w-full sm:w-auto justify-end">
                                <button @click="saveCategoria" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2 rounded-xl transition shadow-2xs w-full sm:w-auto">
                                    {{ editingCategoria ? 'Actualizar' : 'Agregar' }}
                                </button>
                                <button v-if="editingCategoria" @click="editingCategoria = null; formCategoria.reset()"
                                    class="text-xs font-bold text-gray-500 hover:text-gray-700 px-3 py-2 bg-white border border-gray-200 rounded-xl">
                                    Cancelar
                                </button>
                            </div>
                        </div>

                        <!-- Lista de Categorías -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                            <div v-for="cat in categorias" :key="cat.id" class="flex justify-between items-center border border-gray-200/80 p-3.5 rounded-2xl bg-white shadow-2xs">
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2">
                                        <span v-if="cat.icono" class="text-lg">{{ cat.icono }}</span>
                                        <span class="font-bold text-gray-900 text-xs truncate">{{ cat.nombre }}</span>
                                    </div>
                                    <p class="text-[11px] text-gray-400 font-medium mt-0.5">{{ cat.quick_replies_count }} comandos vinculados</p>
                                </div>
                                <div class="flex gap-1 flex-shrink-0">
                                    <button @click="openEditCategoria(cat)" class="p-1.5 hover:bg-blue-50 text-gray-600 hover:text-blue-600 rounded-lg transition text-xs" title="Editar">✏️</button>
                                    <button @click="deleteCategoria(cat.id)" class="p-1.5 hover:bg-red-50 text-gray-600 hover:text-red-600 rounded-lg transition text-xs" title="Eliminar">🗑️</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ========================================== -->
                    <!-- CONTENIDO COMANDOS                         -->
                    <!-- ========================================== -->
                    <div v-if="activeTab === 'comandos'" class="p-4 sm:p-6 space-y-5">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-3">
                            <div>
                                <h3 class="font-bold text-base text-gray-900">Comandos y Atajos Rápidos</h3>
                                <p class="text-xs text-gray-500">Respuestas rápidas activables escribiendo "/" en el chat de conversación</p>
                            </div>
                            <button @click="openCreateComando" class="w-full sm:w-auto bg-blue-600 hover:bg-blue-700 text-white font-bold px-4 py-2 rounded-xl text-xs transition shadow-2xs">
                                + Nuevo Comando
                            </button>
                        </div>

                        <!-- Filtros -->
                        <div class="flex flex-wrap gap-2 text-xs">
                            <select v-model="categoriaFiltro" class="border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 font-medium">
                                <option value="">Todas las categorías</option>
                                <option v-for="cat in categorias" :key="cat.id" :value="cat.id">{{ cat.nombre }}</option>
                            </select>
                            <select v-model="tipoFiltro" class="border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 font-medium">
                                <option value="todos">Todos los tipos</option>
                                <option value="texto">📝 Texto</option>
                                <option value="imagen">🖼️ Imagen</option>
                                <option value="documento">📄 Documento</option>
                                <option value="link">🔗 Link</option>
                            </select>
                        </div>

                        <!-- Lista de comandos agrupados por categoría -->
                        <div v-for="(cmds, categoria) in comandosFiltrados" :key="categoria" class="space-y-3">
                            <h4 class="text-xs font-extrabold uppercase tracking-wider text-blue-600 border-b border-gray-100 pb-1.5">{{ categoria }}</h4>
                            <div class="space-y-2">
                                <div v-for="cmd in cmds" :key="cmd.id" class="border border-gray-200/80 rounded-2xl p-3.5 flex justify-between items-start bg-white hover:bg-blue-50/20 transition shadow-2xs gap-3">
                                    <div class="flex-1 min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <span class="font-mono font-bold text-blue-700 text-xs bg-blue-50 px-2 py-0.5 rounded-lg border border-blue-100">{{ cmd.atajo }}</span>
                                            <span class="text-[10px] uppercase font-bold px-2 py-0.5 rounded-md bg-gray-100 text-gray-600 border border-gray-200">
                                                {{ cmd.tipo === 'texto' ? '📝 Texto' : cmd.tipo === 'imagen' ? '🖼️ Imagen' : cmd.tipo === 'link' ? '🔗 Link' : '📄 Documento' }}
                                            </span>
                                        </div>
                                        <p class="font-bold text-gray-900 text-xs mt-1.5">{{ cmd.titulo }}</p>
                                        <p class="text-xs text-gray-600 leading-relaxed mt-0.5 break-words">{{ cmd.mensaje }}</p>
                                        
                                        <div v-if="cmd.archivo" class="text-[11px] font-semibold text-gray-500 mt-1 flex items-center gap-1">
                                            <span>📎 Archivo:</span>
                                            <span class="text-gray-700 truncate max-w-[200px]">{{ cmd.archivo.nombre_original }}</span>
                                        </div>
                                    </div>
                                    
                                    <div class="flex items-center gap-1 flex-shrink-0">
                                        <button @click="openEditComando(cmd)" class="p-1.5 hover:bg-blue-50 text-gray-600 hover:text-blue-600 rounded-lg transition text-xs" title="Editar">✏️</button>
                                        <button @click="deleteComando(cmd.id)" class="p-1.5 hover:bg-red-50 text-gray-600 hover:text-red-600 rounded-lg transition text-xs" title="Eliminar">🗑️</button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-if="Object.keys(comandosFiltrados).length === 0" class="text-center text-gray-400 py-12 bg-gray-50/50 rounded-2xl border border-dashed border-gray-200">
                            <span class="text-3xl">⚡</span>
                            <p class="text-xs font-bold text-gray-700 mt-2">No se encontraron comandos</p>
                            <p class="text-[11px] text-gray-400">Intenta ajustando los filtros de búsqueda o categoría.</p>
                        </div>

                        <!-- Modal Crear/Editar Comando -->
                        <div v-if="showComandoModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
                            <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-lg shadow-2xl space-y-4">
                                <div class="flex justify-between items-center border-b border-gray-100 pb-3">
                                    <h3 class="text-base font-bold text-gray-900">{{ editingComando ? 'Editar' : 'Nuevo' }} Comando</h3>
                                    <button @click="closeComandoModal" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                                </div>

                                <div class="space-y-3 text-xs">
                                    <div>
                                        <label class="font-bold text-gray-700 block mb-1">Categoría</label>
                                        <select v-model="formComando.category_id" class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20">
                                            <option value="">Seleccionar categoría</option>
                                            <option v-for="cat in categorias" :key="cat.id" :value="cat.id">{{ cat.nombre }}</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label class="font-bold text-gray-700 block mb-1">Tipo de contenido</label>
                                        <select v-model="formComando.tipo" class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20">
                                            <option value="texto">Texto libre</option>
                                            <option value="imagen">Imagen</option>
                                            <option value="documento">Documento</option>
                                            <option value="link">Link externo</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label class="font-bold text-gray-700 block mb-1">Atajo de teclado</label>
                                        <input v-model="formComando.atajo" placeholder="Ej: /precios" class="w-full border border-gray-200 rounded-xl px-3 py-2 font-mono bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" />
                                    </div>

                                    <div>
                                        <label class="font-bold text-gray-700 block mb-1">Título identificador</label>
                                        <input v-model="formComando.titulo" placeholder="Título para menú rápido" class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" />
                                    </div>

                                    <div>
                                        <label class="font-bold text-gray-700 block mb-1">Mensaje de texto</label>
                                        <textarea v-model="formComando.mensaje" placeholder="Mensaje que se enviará al cliente..." class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" rows="3"></textarea>
                                    </div>

                                    <!-- Selector de archivo: solo para imagen/documento -->
                                    <div v-if="formComando.tipo === 'imagen' || formComando.tipo === 'documento'">
                                        <label class="font-bold text-gray-700 block mb-1">Archivo adjunto</label>
                                        <select v-model="formComando.archivo_id" class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20">
                                            <option :value="null">Seleccionar archivo cargado</option>
                                            <option v-for="arch in archivos.filter(a => a.tipo_archivo === formComando.tipo)" :key="arch.id" :value="arch.id">
                                                {{ arch.nombre_original }}
                                            </option>
                                        </select>
                                    </div>

                                    <!-- Selector de link: solo para tipo link -->
                                    <div v-if="formComando.tipo === 'link'">
                                        <label class="font-bold text-gray-700 block mb-1">Link vinculado</label>
                                        <select v-model="formComando.link_id" class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20">
                                            <option :value="null">Seleccionar link cargado</option>
                                            <option v-for="link in links" :key="link.id" :value="link.id">
                                                {{ link.titulo }} ({{ link.url }})
                                            </option>
                                        </select>
                                    </div>
                                </div>

                                <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                                    <button @click="closeComandoModal" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-xs font-bold">Cancelar</button>
                                    <button @click="saveComando(); closeComandoModal()" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-bold shadow-2xs">Guardar</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ========================================== -->
                    <!-- CONTENIDO ARCHIVOS                         -->
                    <!-- ========================================== -->
                    <div v-if="activeTab === 'archivos'" class="p-4 sm:p-6 space-y-5">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-3">
                            <div>
                                <h3 class="font-bold text-base text-gray-900">Archivos y Enlaces</h3>
                                <p class="text-xs text-gray-500">Sube imágenes, PDF o enlaces para adjuntar a tus comandos de texto</p>
                            </div>
                            <div class="flex flex-wrap gap-1.5">
                                <button @click="openUploadArchivo('documento')" class="bg-gray-100 hover:bg-gray-200 text-gray-800 font-bold px-3 py-1.5 rounded-xl text-xs transition">📄 + Documento</button>
                                <button @click="openUploadArchivo('imagen')" class="bg-gray-100 hover:bg-gray-200 text-gray-800 font-bold px-3 py-1.5 rounded-xl text-xs transition">🖼️ + Imagen</button>
                                <button @click="showLinkModal = true" class="bg-gray-100 hover:bg-gray-200 text-gray-800 font-bold px-3 py-1.5 rounded-xl text-xs transition">🔗 + Link</button>
                            </div>
                        </div>

                        <!-- Subpestañas -->
                        <div class="flex space-x-2 border-b border-gray-100 pb-2 text-xs font-bold">
                            <button @click="archivoSubTab = 'documento'" :class="['px-3 py-1.5 rounded-lg transition-all', archivoSubTab === 'documento' ? 'bg-blue-50 text-blue-600' : 'text-gray-500 hover:text-gray-900']">📄 Documentos</button>
                            <button @click="archivoSubTab = 'imagen'" :class="['px-3 py-1.5 rounded-lg transition-all', archivoSubTab === 'imagen' ? 'bg-blue-50 text-blue-600' : 'text-gray-500 hover:text-gray-900']">🖼️ Imágenes</button>
                            <button @click="archivoSubTab = 'link'" :class="['px-3 py-1.5 rounded-lg transition-all', archivoSubTab === 'link' ? 'bg-blue-50 text-blue-600' : 'text-gray-500 hover:text-gray-900']">🔗 Links</button>
                        </div>

                        <!-- Documentos -->
                        <div v-if="archivoSubTab === 'documento'" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                            <div v-for="arch in archivos.filter(a => a.tipo_archivo === 'documento')" :key="arch.id" class="border border-gray-200/80 rounded-2xl p-3 text-center bg-white shadow-2xs flex flex-col justify-between">
                                <div class="py-2">
                                    <span class="text-4xl">📄</span>
                                    <p class="text-xs font-bold text-gray-800 truncate mt-1">{{ arch.nombre_original }}</p>
                                </div>
                                <button @click="deleteArchivo(arch.id)" class="text-red-600 font-bold text-xs hover:bg-red-50 py-1 rounded-lg transition">Eliminar</button>
                            </div>
                        </div>

                        <!-- Imágenes -->
                        <div v-if="archivoSubTab === 'imagen'" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                            <div v-for="arch in archivos.filter(a => a.tipo_archivo === 'imagen')" :key="arch.id" class="border border-gray-200/80 rounded-2xl p-2.5 text-center bg-white shadow-2xs flex flex-col justify-between space-y-2">
                                <div class="overflow-hidden rounded-xl border border-gray-100 h-24 bg-gray-50">
                                    <img :src="'/storage/' + arch.ruta_archivo" class="w-full h-full object-cover" />
                                </div>
                                <p class="text-xs font-bold text-gray-800 truncate">{{ arch.nombre_original }}</p>
                                <button @click="deleteArchivo(arch.id)" class="text-red-600 font-bold text-xs hover:bg-red-50 py-1 rounded-lg transition">Eliminar</button>
                            </div>
                        </div>

                        <!-- Links -->
                        <div v-if="archivoSubTab === 'link'" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                            <div v-for="link in links" :key="link.id" class="border border-gray-200/80 rounded-2xl p-3 bg-white shadow-2xs flex flex-col justify-between space-y-2">
                                <div class="h-28 overflow-hidden rounded-xl border border-gray-100 bg-gray-50">
                                    <img v-if="link.imagen" :src="link.imagen" class="w-full h-full object-cover" />
                                    <div v-else class="w-full h-full flex items-center justify-center text-gray-400 text-xs font-medium">Sin vista previa</div>
                                </div>
                                <div>
                                    <p class="font-bold text-xs text-gray-900 truncate">{{ link.titulo }}</p>
                                    <p class="text-[11px] text-gray-500 font-mono truncate mt-0.5">{{ link.url }}</p>
                                </div>
                                <button @click="deleteLink(link.id)" class="text-red-600 font-bold text-xs hover:bg-red-50 py-1 rounded-lg transition text-left">Eliminar</button>
                            </div>
                        </div>

                        <!-- Modal subir archivo -->
                        <div v-if="showArchivoModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
                            <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-sm shadow-2xl space-y-4">
                                <div class="flex justify-between items-center border-b border-gray-100 pb-2">
                                    <h3 class="text-base font-bold text-gray-900">Subir archivo</h3>
                                    <button @click="showArchivoModal = false" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                                </div>
                                
                                <input type="file" @input="formArchivo.file = $event.target.files[0]" class="w-full border border-gray-200 rounded-xl p-2 text-xs bg-gray-50/50 file:mr-3 file:py-1 file:px-2 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-blue-50 file:text-blue-700" />
                                
                                <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                                    <button @click="showArchivoModal = false" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-xs font-bold">Cancelar</button>
                                    <button @click="uploadArchivo" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-bold shadow-2xs">Subir</button>
                                </div>
                            </div>
                        </div>

                        <!-- Modal para agregar link -->
                        <div v-if="showLinkModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
                            <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-md shadow-2xl space-y-4">
                                <div class="flex justify-between items-center border-b border-gray-100 pb-2">
                                    <h3 class="text-base font-bold text-gray-900">Agregar Enlace / Link</h3>
                                    <button @click="showLinkModal = false" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                                </div>

                                <div>
                                    <label class="text-xs font-bold text-gray-700 block mb-1">URL pública</label>
                                    <input v-model="formLink.url" type="url" placeholder="https://..." class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" />
                                </div>

                                <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                                    <button @click="showLinkModal = false" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-xs font-bold">Cancelar</button>
                                    <button @click="saveLink" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-bold shadow-2xs">Guardar</button>
                                </div>
                            </div>
                        </div>

                    </div>

                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>