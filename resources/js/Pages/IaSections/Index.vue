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
        <div class="py-8 bg-gray-50 min-h-screen">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                
                <!-- Encabezado Principal -->
                <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center bg-white p-6 rounded-2xl shadow-sm border mb-8 gap-4">
                    <div>
                        <h2 class="text-2xl font-bold text-gray-800 flex items-center gap-2">
                            📚 Catálogos y Material de Ventas
                        </h2>
                        <p class="text-sm text-gray-500 mt-1">
                            Configura los archivos y enlaces que la Inteligencia Artificial enviará automáticamente a tus clientes por WhatsApp.
                        </p>
                    </div>
                    <button @click="openCreateSection" class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-2.5 rounded-xl font-medium text-sm transition-all shadow-md flex items-center gap-2">
                        <span>+</span> Nueva Categoría
                    </button>
                </div>

                <!-- Lista de Categorías/Secciones -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div v-for="section in sections" :key="section.id" class="bg-white rounded-2xl border border-gray-100 shadow-sm hover:shadow-md transition-all p-6 flex flex-col justify-between">
                        
                        <div>
                            <!-- Cabecera de Tarjeta -->
                            <div class="flex justify-between items-center pb-4 border-b">
                                <div>
                                    <h3 class="font-bold text-lg text-gray-800">{{ section.name }}</h3>
                                    <p class="text-xs text-gray-400 mt-0.5">{{ section.description || 'Sin descripción' }}</p>
                                </div>
                                <div class="flex items-center gap-1.5 bg-gray-50 p-1.5 rounded-xl border">
                                    <button @click="openEditSection(section)" title="Editar categoría" class="p-1.5 hover:bg-white rounded-lg text-gray-600 hover:text-indigo-600 text-xs transition-colors">✏️</button>
                                    <button @click="deleteSection(section.id)" title="Eliminar categoría" class="p-1.5 hover:bg-white rounded-lg text-gray-600 hover:text-red-600 text-xs transition-colors">🗑️</button>
                                </div>
                            </div>

                            <!-- Lista de Productos Vinculados -->
                            <div class="my-4">
                                <div class="flex justify-between items-center mb-2">
                                    <span class="text-xs font-semibold uppercase tracking-wider text-gray-400">Productos Vinculados</span>
                                    <button @click="openProductsModal(section)" class="text-xs text-indigo-600 font-semibold hover:underline flex items-center gap-1">
                                        ⚙️ Administrar Productos ({{ section.products?.length || 0 }})
                                    </button>
                                </div>
                                <div class="flex flex-wrap gap-1.5">
                                    <span v-for="p in section.products" :key="p.id" class="px-2.5 py-1 bg-indigo-50 text-indigo-700 rounded-lg text-xs font-medium">
                                        {{ p.nombre }}
                                    </span>
                                    <span v-if="!section.products || section.products.length === 0" class="text-xs text-gray-400 italic">
                                        Ningún producto asignado a esta categoría.
                                    </span>
                                </div>
                            </div>

                            <!-- Filas de Recursos (PDF, Imagen, Link) -->
                            <div class="space-y-3 mt-5">
                                <span class="text-xs font-semibold uppercase tracking-wider text-gray-400 block mb-1">Archivos y Enlaces Disponibles</span>

                                <div v-for="typeConfig in [
                                    { key: 'pdf', label: 'Catálogo PDF', icon: '📄', desc: 'Documento en PDF' },
                                    { key: 'image', label: 'Imagen Promocional', icon: '🖼️', desc: 'Banner o foto comercial' },
                                    { key: 'link', label: 'Enlace Web / Video', icon: '🔗', desc: 'URL externa o video' }
                                ]" :key="typeConfig.key"
                                class="flex items-center justify-between p-3 rounded-xl border bg-gray-50/50 hover:bg-gray-50 transition-colors">
                                    
                                    <!-- Info del Recurso -->
                                    <div class="flex items-center gap-3">
                                        <div class="w-10 h-10 rounded-xl bg-white border flex items-center justify-center text-lg shadow-sm">
                                            {{ typeConfig.icon }}
                                        </div>
                                        <div>
                                            <p class="text-sm font-semibold text-gray-800">{{ typeConfig.label }}</p>
                                            <p class="text-xs text-gray-500">
                                                <template v-if="section.resources?.find(r => r.type === typeConfig.key)">
                                                    <span class="text-green-600 font-medium">✓ Cargado</span> 
                                                    <span class="text-gray-400 font-mono text-[11px] ml-1">
                                                        ({{ section.resources.find(r => r.type === typeConfig.key).path?.substring(0,25) }}...)
                                                    </span>
                                                </template>
                                                <template v-else>
                                                    <span class="text-gray-400">No se ha subido archivo</span>
                                                </template>
                                            </p>
                                        </div>
                                    </div>

                                    <!-- Acciones y Toggle -->
                                    <div class="flex items-center gap-3">
                                        <button @click="openUploadModal(section, typeConfig.key)" class="px-3 py-1.5 bg-white border rounded-lg text-xs font-medium text-gray-700 hover:bg-gray-100 transition-colors shadow-sm">
                                            {{ section.resources?.find(r => r.type === typeConfig.key) ? 'Cambiar' : 'Subir' }}
                                        </button>

                                        <!-- Toggle Switch -->
                                        <label class="relative inline-flex items-center cursor-pointer">
                                            <input type="checkbox"
                                                :checked="section.resources?.find(r => r.type === typeConfig.key)?.pivot?.is_active ?? false"
                                                :disabled="!section.resources?.find(r => r.type === typeConfig.key)"
                                                @change="toggleResourceStatus(section, section.resources?.find(r => r.type === typeConfig.key))"
                                                class="sr-only peer">
                                            <div class="w-9 h-5 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:bg-emerald-500 peer-disabled:opacity-40"></div>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>

                <!-- Modal Sección -->
                <div v-if="showSectionModal" class="fixed inset-0 bg-black/40 backdrop-blur-sm flex items-center justify-center z-50 p-4">
                    <div class="bg-white rounded-2xl p-6 w-full max-w-md shadow-xl border">
                        <h3 class="text-lg font-bold text-gray-800 mb-4">{{ editingSection ? 'Editar' : 'Nueva' }} Categoría</h3>
                        <div class="space-y-4">
                            <div>
                                <label class="text-xs font-semibold text-gray-600 block mb-1">Nombre de la Categoría</label>
                                <input v-model="sectionForm.name" type="text" placeholder="Ej: Carne de Cuy, Pollo, General..." class="w-full border-gray-300 rounded-xl text-sm focus:ring-indigo-500 focus:border-indigo-500" />
                            </div>
                            <div>
                                <label class="text-xs font-semibold text-gray-600 block mb-1">Descripción corta</label>
                                <textarea v-model="sectionForm.description" placeholder="Instrucciones breves..." class="w-full border-gray-300 rounded-xl text-sm focus:ring-indigo-500 focus:border-indigo-500" rows="3"></textarea>
                            </div>
                        </div>
                        <div class="flex justify-end gap-2 mt-6">
                            <button @click="showSectionModal = false" class="px-4 py-2 rounded-xl text-sm text-gray-600 hover:bg-gray-100 font-medium">Cancelar</button>
                            <button @click="saveSection" class="px-5 py-2 rounded-xl text-sm bg-indigo-600 hover:bg-indigo-700 text-white font-medium shadow-sm">Guardar</button>
                        </div>
                    </div>
                </div>

                <!-- Modal Subir Recurso/Archivo -->
                <div v-if="showUploadModal" class="fixed inset-0 bg-black/40 backdrop-blur-sm flex items-center justify-center z-50 p-4">
                    <div class="bg-white rounded-2xl p-6 w-full max-w-md shadow-xl border">
                        <h3 class="text-lg font-bold text-gray-800 mb-1">
                            Subir {{ activeType === 'pdf' ? 'PDF' : activeType === 'image' ? 'Imagen' : 'Enlace' }}
                        </h3>
                        <p class="text-xs text-gray-500 mb-4">Categoría: <span class="font-semibold text-indigo-600">{{ activeSection?.name }}</span></p>

                        <div class="space-y-4">
                            <!-- Archivo PDF / Imagen -->
                            <div v-if="activeType !== 'link'">
                                <label class="text-xs font-semibold text-gray-600 block mb-1">Seleccionar archivo desde la PC</label>
                                <input type="file" 
                                    :accept="activeType === 'pdf' ? '.pdf' : 'image/*'" 
                                    @change="e => uploadForm.path = e.target.files[0]"
                                    class="w-full border border-gray-300 rounded-xl p-2 text-sm file:mr-4 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" />
                            </div>

                            <!-- Link / URL -->
                            <div v-else>
                                <label class="text-xs font-semibold text-gray-600 block mb-1">Enlace / URL pública</label>
                                <input v-model="uploadForm.link" type="url" placeholder="https://youtube.com/..." class="w-full border-gray-300 rounded-xl text-sm focus:ring-indigo-500 focus:border-indigo-500" />
                            </div>

                            <label class="flex items-center gap-2 text-sm text-gray-700 pt-2 cursor-pointer">
                                <input type="checkbox" v-model="uploadForm.is_active" class="rounded text-indigo-600 focus:ring-indigo-500" />
                                <span>Activar inmediatamente para la IA</span>
                            </label>
                        </div>

                        <div class="flex justify-end gap-2 mt-6">
                            <button @click="showUploadModal = false" class="px-4 py-2 rounded-xl text-sm text-gray-600 hover:bg-gray-100 font-medium">Cancelar</button>
                            <button type="button" @click="saveUpload" class="px-5 py-2 rounded-xl text-sm bg-indigo-600 hover:bg-indigo-700 text-white font-medium shadow-sm">Guardar y Activar</button>
                        </div>
                    </div>
                </div>

                <!-- Modal Productos -->
                <div v-if="showProductsModal" class="fixed inset-0 bg-black/40 backdrop-blur-sm flex items-center justify-center z-50 p-4">
                    <div class="bg-white rounded-2xl p-6 w-full max-w-md max-h-[80vh] flex flex-col justify-between shadow-xl border">
                        <div>
                            <h3 class="text-lg font-bold text-gray-800 mb-1">Asignar Productos</h3>
                            <p class="text-xs text-gray-500 mb-4">Selecciona qué productos pertenecen a <span class="font-semibold text-indigo-600">{{ currentSectionForProducts?.name }}</span></p>

                            <div class="space-y-2 overflow-y-auto max-h-[40vh] pr-2">
                                <div v-for="product in products" :key="product.id" class="flex items-center justify-between p-2.5 rounded-xl border bg-gray-50 hover:bg-gray-100 transition-colors">
                                    <label class="flex items-center gap-3 cursor-pointer w-full">
                                        <input type="checkbox"
                                            :checked="selectedProductIds.includes(product.id)"
                                            :disabled="!!isProductAssignedElsewhere(product.id, currentSectionForProducts?.id)"
                                            @change="toggleProduct(product.id)"
                                            class="rounded text-indigo-600 focus:ring-indigo-500" />
                                        <div class="text-xs">
                                            <p class="font-semibold text-gray-800">{{ product.nombre }}</p>
                                            <p class="text-gray-400">S/ {{ product.precio }} ({{ product.unidad }})</p>
                                        </div>
                                    </label>

                                    <span v-if="isProductAssignedElsewhere(product.id, currentSectionForProducts?.id)" class="text-[10px] bg-red-100 text-red-600 px-2 py-0.5 rounded-md whitespace-nowrap font-medium">
                                        En {{ isProductAssignedElsewhere(product.id, currentSectionForProducts?.id) }}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="flex justify-end gap-2 mt-6 pt-4 border-t">
                            <button @click="showProductsModal = false" class="px-4 py-2 rounded-xl text-sm text-gray-600 hover:bg-gray-100 font-medium">Cancelar</button>
                            <button @click="saveProducts" class="px-5 py-2 rounded-xl text-sm bg-indigo-600 hover:bg-indigo-700 text-white font-medium shadow-sm">Guardar Selección</button>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </AuthenticatedLayout>
</template>