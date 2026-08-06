<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    sections: Array,
    products: Array,
    resources: Array,
});

// Modal para Crear/Editar Sección
const showSectionModal = ref(false);
const editingSection = ref(null);
const sectionForm = useForm({ name: '', description: '' });

function openCreateSection() {
    editingSection.value = null;
    sectionForm.reset();
    showSectionModal.value = true;
}

function openEditSection(section) {
    editingSection.value = section;
    sectionForm.name = section.name;
    sectionForm.description = section.description;
    showSectionModal.value = true;
}

function saveSection() {
    if (editingSection.value) {
        sectionForm.put(route('ia-sections.sections.update', editingSection.value.id), { onSuccess: () => showSectionModal.value = false });
    } else {
        sectionForm.post(route('ia-sections.sections.store'), { onSuccess: () => showSectionModal.value = false });
    }
}

function deleteSection(id) {
    if (confirm('¿Estás seguro de eliminar esta categoría/sección?')) {
        router.delete(route('ia-sections.sections.destroy', id));
    }
}

// Modal Productos
const showProductsModal = ref(false);
const currentSectionForProducts = ref(null);
const selectedProductIds = ref([]);

function openProductsModal(section) {
    currentSectionForProducts.value = section;
    selectedProductIds.value = section.products ? section.products.map(p => p.id) : [];
    showProductsModal.value = true;
}

function toggleProduct(id) {
    const idx = selectedProductIds.value.indexOf(id);
    idx > -1 ? selectedProductIds.value.splice(idx, 1) : selectedProductIds.value.push(id);
}

function saveProducts() {
    router.post(route('ia-sections.sections.products', currentSectionForProducts.value.id), {
        product_ids: selectedProductIds.value,
    }, { onSuccess: () => showProductsModal.value = false });
}

// Modal Subir/Editar Archivo o Link directo desde la Sección
const showUploadModal = ref(false);
const activeSection = ref(null);
const activeType = ref('pdf'); // pdf, image, link
const uploadForm = useForm({
    name: '',
    type: 'pdf',
    path: null,
    link: '',
    assign_to_section_id: null,
    is_active: true,
});

function openUploadModal(section, type) {
    activeSection.value = section;
    activeType.value = type;
    const existing = section.resources?.find(r => r.type === type);

    uploadForm.reset();
    uploadForm.type = type;
    uploadForm.assign_to_section_id = section.id;
    uploadForm.name = existing ? existing.name : `Catálogo ${type.toUpperCase()} - ${section.name}`;
    uploadForm.link = (type === 'link' && existing) ? existing.path : '';
    uploadForm.is_active = existing?.pivot?.is_active ?? true;

    showUploadModal.value = true;
}

function saveUpload() {
    uploadForm.post(route('ia-sections.resources.store'), {
        onSuccess: () => {
            console.log('¡Guardado con éxito!');
            showUploadModal.value = false;
        },
        onError: (errors) => {
            console.log('Errores de validación de Laravel:', errors);
        },
    });
}

// Switch directo Activar / Desactivar
function toggleResourceStatus(section, resource) {
    if (!resource) return;
    const newStatus = !(resource.pivot?.is_active ?? false);
    router.post(route('ia-sections.sections.resources.assign', section.id), {
        resource_id: resource.id,
        order: resource.pivot?.order ?? 1,
        is_active: newStatus,
    });
}

function isProductAssignedElsewhere(productId, sectionId) {
    for (const s of props.sections) {
        if (s.id === sectionId) continue;
        if (s.products?.some(p => p.id === productId)) return s.name;
    }
    return null;
}
</script>

<template>
    <Head title="Gestión de Catálogos" />
    <AuthenticatedLayout>
        <div class="py-6 sm:py-8 bg-gray-50/50 min-h-screen">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                
                <!-- Encabezado Principal -->
                <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center bg-white p-5 sm:p-6 rounded-2xl shadow-2xs border border-gray-100 gap-4">
                    <div>
                        <h2 class="text-xl sm:text-2xl font-bold text-gray-900 tracking-tight flex items-center gap-2">
                            📚 Catálogos y Material de Ventas
                        </h2>
                        <p class="text-xs sm:text-sm text-gray-500 mt-1 leading-relaxed">
                            Configura los archivos y enlaces que la Inteligencia Artificial enviará automáticamente a tus clientes por WhatsApp.
                        </p>
                    </div>
                    <button @click="openCreateSection" class="w-full sm:w-auto bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white px-5 py-2.5 rounded-xl font-bold text-xs sm:text-sm transition-all shadow-2xs flex items-center justify-center gap-2">
                        <span>+</span>
                        <span>Nueva Categoría</span>
                    </button>
                </div>

                <!-- Lista de Categorías/Secciones -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div v-for="section in sections" :key="section.id" class="bg-white rounded-2xl border border-gray-100 shadow-2xs hover:shadow-xs transition-all p-5 sm:p-6 flex flex-col justify-between space-y-5">
                        
                        <div>
                            <!-- Cabecera de Tarjeta -->
                            <div class="flex justify-between items-start pb-4 border-b border-gray-100 gap-3">
                                <div>
                                    <h3 class="font-bold text-base sm:text-lg text-gray-900">{{ section.name }}</h3>
                                    <p class="text-xs text-gray-500 mt-0.5">{{ section.description || 'Sin descripción' }}</p>
                                </div>
                                <div class="flex items-center gap-1 bg-gray-50 p-1 rounded-xl border border-gray-200/80 flex-shrink-0">
                                    <button @click="openEditSection(section)" title="Editar categoría" class="p-1.5 hover:bg-white rounded-lg text-gray-600 hover:text-blue-600 text-xs transition-colors">✏️</button>
                                    <button @click="deleteSection(section.id)" title="Eliminar categoría" class="p-1.5 hover:bg-white rounded-lg text-gray-600 hover:text-red-600 text-xs transition-colors">🗑️</button>
                                </div>
                            </div>

                            <!-- Lista de Productos Vinculados -->
                            <div class="my-4">
                                <div class="flex justify-between items-center mb-2">
                                    <span class="text-xs font-bold uppercase tracking-wider text-gray-400">Productos Vinculados</span>
                                    <button @click="openProductsModal(section)" class="text-xs text-blue-600 font-bold hover:underline flex items-center gap-1">
                                        ⚙️ Administrar ({{ section.products?.length || 0 }})
                                    </button>
                                </div>
                                <div class="flex flex-wrap gap-1.5">
                                    <span v-for="p in section.products" :key="p.id" class="px-2.5 py-1 bg-blue-50 text-blue-700 rounded-lg text-xs font-semibold border border-blue-100">
                                        {{ p.nombre }}
                                    </span>
                                    <span v-if="!section.products || section.products.length === 0" class="text-xs text-gray-400 italic">
                                        Ningún producto asignado a esta categoría.
                                    </span>
                                </div>
                            </div>

                            <!-- Filas de Recursos (PDF, Imagen, Link) -->
                            <div class="space-y-2.5 mt-5">
                                <span class="text-xs font-bold uppercase tracking-wider text-gray-400 block mb-1">Archivos y Enlaces Disponibles</span>

                                <div v-for="typeConfig in [
                                    { key: 'pdf', label: 'Catálogo PDF', icon: '📄', desc: 'Documento en PDF' },
                                    { key: 'image', label: 'Imagen Promocional', icon: '🖼️', desc: 'Banner o foto comercial' },
                                    { key: 'link', label: 'Enlace Web / Video', icon: '🔗', desc: 'URL externa o video' }
                                ]" :key="typeConfig.key"
                                class="flex items-center justify-between p-3 rounded-xl border border-gray-100 bg-gray-50/50 hover:bg-gray-50 transition-colors gap-2">
                                    
                                    <!-- Info del Recurso -->
                                    <div class="flex items-center gap-3 min-w-0 flex-1">
                                        <div class="w-9 h-9 rounded-xl bg-white border border-gray-200 flex items-center justify-center text-base shadow-2xs flex-shrink-0">
                                            {{ typeConfig.icon }}
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <p class="text-xs font-bold text-gray-900 truncate">{{ typeConfig.label }}</p>
                                            <p class="text-[11px] text-gray-500 truncate">
                                                <template v-if="section.resources?.find(r => r.type === typeConfig.key)">
                                                    <span class="text-emerald-600 font-bold">✓ Cargado</span> 
                                                    <span class="text-gray-400 font-mono text-[10px] ml-1">
                                                        ({{ section.resources.find(r => r.type === typeConfig.key).path?.substring(0,20) }}...)
                                                    </span>
                                                </template>
                                                <template v-else>
                                                    <span class="text-gray-400">No cargado</span>
                                                </template>
                                            </p>
                                        </div>
                                    </div>

                                    <!-- Acciones y Toggle -->
                                    <div class="flex items-center gap-2 flex-shrink-0">
                                        <button @click="openUploadModal(section, typeConfig.key)" class="px-2.5 py-1 bg-white border border-gray-200 rounded-lg text-xs font-bold text-gray-700 hover:bg-gray-100 transition shadow-2xs">
                                            {{ section.resources?.find(r => r.type === typeConfig.key) ? 'Cambiar' : 'Subir' }}
                                        </button>

                                        <!-- Toggle Switch -->
                                        <button 
                                            type="button"
                                            :disabled="!section.resources?.find(r => r.type === typeConfig.key)"
                                            @click="toggleResourceStatus(section, section.resources?.find(r => r.type === typeConfig.key))"
                                            :class="[
                                                'relative inline-flex h-5 w-9 items-center rounded-full transition-colors p-0.5',
                                                (section.resources?.find(r => r.type === typeConfig.key)?.pivot?.is_active ?? false) ? 'bg-emerald-600' : 'bg-gray-300',
                                                !section.resources?.find(r => r.type === typeConfig.key) ? 'opacity-40 cursor-not-allowed' : 'cursor-pointer'
                                            ]"
                                        >
                                            <span :class="[
                                                'inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition',
                                                (section.resources?.find(r => r.type === typeConfig.key)?.pivot?.is_active ?? false) ? 'translate-x-4' : 'translate-x-0'
                                            ]"></span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>

                <!-- Modal Sección -->
                <div v-if="showSectionModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
                    <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-md shadow-2xl space-y-4">
                        <div class="flex justify-between items-center border-b border-gray-100 pb-3">
                            <h3 class="text-base font-bold text-gray-900">{{ editingSection ? 'Editar' : 'Nueva' }} Categoría</h3>
                            <button @click="showSectionModal = false" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                        </div>
                        
                        <div class="space-y-3">
                            <div>
                                <label class="text-xs font-bold text-gray-700 block mb-1">Nombre de la Categoría</label>
                                <input v-model="sectionForm.name" type="text" placeholder="Ej: Carne de Cuy, Pollo, General..." class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" />
                            </div>
                            <div>
                                <label class="text-xs font-bold text-gray-700 block mb-1">Descripción corta</label>
                                <textarea v-model="sectionForm.description" placeholder="Instrucciones breves..." class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" rows="3"></textarea>
                            </div>
                        </div>

                        <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                            <button @click="showSectionModal = false" class="px-4 py-2 rounded-xl text-xs font-bold text-gray-700 bg-gray-100 hover:bg-gray-200">Cancelar</button>
                            <button @click="saveSection" class="px-4 py-2 rounded-xl text-xs bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold shadow-2xs">Guardar</button>
                        </div>
                    </div>
                </div>

                <!-- Modal Subir Recurso/Archivo -->
                <div v-if="showUploadModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
                    <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-md shadow-2xl space-y-4">
                        <div class="flex justify-between items-center border-b border-gray-100 pb-3">
                            <div>
                                <h3 class="text-base font-bold text-gray-900">
                                    Subir {{ activeType === 'pdf' ? 'PDF' : activeType === 'image' ? 'Imagen' : 'Enlace' }}
                                </h3>
                                <p class="text-xs text-gray-500">Categoría: <span class="font-bold text-blue-600">{{ activeSection?.name }}</span></p>
                            </div>
                            <button @click="showUploadModal = false" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                        </div>

                        <div class="space-y-4">
                            <!-- Archivo PDF / Imagen -->
                            <div v-if="activeType !== 'link'">
                                <label class="text-xs font-bold text-gray-700 block mb-1">Seleccionar archivo desde el equipo</label>
                                <input type="file" 
                                    :accept="activeType === 'pdf' ? '.pdf' : 'image/*'" 
                                    @change="e => uploadForm.path = e.target.files[0]" 
                                    class="w-full border border-gray-200 rounded-xl p-1.5 text-xs bg-gray-50/50 file:mr-3 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100" />
                            </div>

                            <!-- Link / URL -->
                            <div v-else>
                                <label class="text-xs font-bold text-gray-700 block mb-1">Enlace / URL pública</label>
                                <input v-model="uploadForm.link" type="url" placeholder="https://youtube.com/..." class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" />
                            </div>

                            <label class="flex items-center gap-2 text-xs font-bold text-gray-700 pt-1 cursor-pointer">
                                <input type="checkbox" v-model="uploadForm.is_active" class="rounded text-blue-600 focus:ring-blue-500/20" />
                                <span>Activar inmediatamente para la IA</span>
                            </label>
                        </div>

                        <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                            <button @click="showUploadModal = false" class="px-4 py-2 rounded-xl text-xs font-bold text-gray-700 bg-gray-100 hover:bg-gray-200">Cancelar</button>
                            <button type="button" @click="saveUpload" class="px-4 py-2 rounded-xl text-xs bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold shadow-2xs">Guardar y Activar</button>
                        </div>
                    </div>
                </div>

                <!-- Modal Productos -->
                <div v-if="showProductsModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
                    <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-md max-h-[85vh] flex flex-col justify-between shadow-2xl space-y-4">
                        <div>
                            <div class="flex justify-between items-center border-b border-gray-100 pb-3 mb-3">
                                <div>
                                    <h3 class="text-base font-bold text-gray-900">Asignar Productos</h3>
                                    <p class="text-xs text-gray-500">Selecciona qué productos pertenecen a <span class="font-bold text-blue-600">{{ currentSectionForProducts?.name }}</span></p>
                                </div>
                                <button @click="showProductsModal = false" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                            </div>

                            <div class="space-y-1.5 overflow-y-auto max-h-[45vh] pr-1">
                                <div v-for="product in products" :key="product.id" class="flex items-center justify-between p-2.5 rounded-xl border border-gray-200/80 bg-gray-50/50 hover:bg-gray-100/80 transition-colors">
                                    <label class="flex items-center gap-2.5 cursor-pointer w-full">
                                        <input type="checkbox"
                                            :checked="selectedProductIds.includes(product.id)"
                                            :disabled="!!isProductAssignedElsewhere(product.id, currentSectionForProducts?.id)"
                                            @change="toggleProduct(product.id)"
                                            class="rounded text-blue-600 focus:ring-blue-500/20" />
                                        <div class="text-xs">
                                            <p class="font-bold text-gray-900">{{ product.nombre }}</p>
                                            <p class="text-gray-500">S/ {{ product.precio }} ({{ product.unidad }})</p>
                                        </div>
                                    </label>

                                    <span v-if="isProductAssignedElsewhere(product.id, currentSectionForProducts?.id)" class="text-[10px] bg-red-50 text-red-600 px-2 py-0.5 rounded-md font-bold border border-red-100 whitespace-nowrap">
                                        En {{ isProductAssignedElsewhere(product.id, currentSectionForProducts?.id) }}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                            <button @click="showProductsModal = false" class="px-4 py-2 rounded-xl text-xs font-bold text-gray-700 bg-gray-100 hover:bg-gray-200">Cancelar</button>
                            <button @click="saveProducts" class="px-4 py-2 rounded-xl text-xs bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold shadow-2xs">Guardar Selección</button>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </AuthenticatedLayout>
</template>