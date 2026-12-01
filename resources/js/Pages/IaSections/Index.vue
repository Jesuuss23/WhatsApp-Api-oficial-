<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { FileText, FolderOpen, Image as ImageIcon, Link2, Pencil, Plus, Settings2, Trash2, Upload } from 'lucide-vue-next';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSwitch, UiTextarea } from '@/Components/ui';
import { money } from '@/lib/format';

const resourceTypes = [
    { key: 'pdf', label: 'Catálogo PDF', icon: FileText, desc: 'Documento en PDF' },
    { key: 'image', label: 'Imagen promocional', icon: ImageIcon, desc: 'Banner o foto comercial' },
    { key: 'link', label: 'Enlace web o video', icon: Link2, desc: 'URL externa o video' },
];
const resourceOf = (section, type) => section.resources?.find((r) => r.type === type);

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
    sectionForm.clearErrors();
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

function deleteSection(section) {
    if (confirm(`¿Eliminar la categoría “${section.name}”? Sus archivos dejarán de enviarse.`)) {
        router.delete(route('ia-sections.sections.destroy', section.id), { preserveScroll: true });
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
    }, { preserveScroll: true, onSuccess: () => (showProductsModal.value = false) });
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
        preserveScroll: true,
        onSuccess: () => (showUploadModal.value = false),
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
    }, { preserveScroll: true });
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
    <AuthenticatedLayout title="Catálogos para la IA">
        <PageHeader title="Catálogos para la IA" description="Archivos y enlaces que la IA envía a tus clientes por WhatsApp, agrupados por categoría de producto.">
            <UiButton variant="primary" :icon="Plus" @click="openCreateSection">Nueva categoría</UiButton>
        </PageHeader>

        <UiCard v-if="!sections.length">
            <UiEmpty :icon="FolderOpen" title="Aún no hay categorías" description="Crea una categoría, vincula productos y sube su catálogo en PDF, una imagen o un enlace.">
                <UiButton variant="primary" :icon="Plus" @click="openCreateSection">Crear categoría</UiButton>
            </UiEmpty>
        </UiCard>

        <div class="grid gap-4 lg:grid-cols-2">
            <UiCard v-for="section in sections" :key="section.id">
                <template #header>
                    <div class="min-w-0">
                        <h2 class="text-base font-semibold text-fg">{{ section.name }}</h2>
                        <p class="mt-0.5 text-xs text-fg-subtle">{{ section.description || 'Sin descripción' }}</p>
                    </div>
                </template>
                <template #actions>
                    <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar categoría" @click="openEditSection(section)" />
                    <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar categoría" @click="deleteSection(section)" />
                </template>

                <div class="space-y-5">
                    <div>
                        <div class="mb-2 flex items-center justify-between">
                            <span class="ui-label">Productos vinculados</span>
                            <UiButton size="xs" variant="ghost" :icon="Settings2" @click="openProductsModal(section)">Administrar ({{ section.products?.length || 0 }})</UiButton>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <UiBadge v-for="p in section.products" :key="p.id" tone="primary">{{ p.nombre }}</UiBadge>
                            <span v-if="!section.products?.length" class="text-xs text-fg-subtle">Ningún producto asignado.</span>
                        </div>
                    </div>

                    <div class="space-y-2">
                        <span class="ui-label">Archivos y enlaces</span>
                        <div v-for="t in resourceTypes" :key="t.key" class="flex items-center justify-between gap-3 rounded-lg border border-line p-3">
                            <div class="flex min-w-0 flex-1 items-center gap-3">
                                <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-subtle text-fg-muted"><component :is="t.icon" class="h-4 w-4" /></span>
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium text-fg">{{ t.label }}</p>
                                    <p class="truncate text-xs">
                                        <template v-if="resourceOf(section, t.key)">
                                            <span class="font-medium text-success">Cargado</span>
                                            <span class="ml-1 font-mono text-fg-subtle">{{ resourceOf(section, t.key).name }}</span>
                                        </template>
                                        <span v-else class="text-fg-subtle">{{ t.desc }} · sin cargar</span>
                                    </p>
                                </div>
                            </div>
                            <div class="flex shrink-0 items-center gap-2">
                                <UiButton size="xs" :icon="Upload" @click="openUploadModal(section, t.key)">{{ resourceOf(section, t.key) ? 'Cambiar' : 'Subir' }}</UiButton>
                                <UiSwitch
                                    size="sm"
                                    :model-value="resourceOf(section, t.key)?.pivot?.is_active ?? false"
                                    :disabled="!resourceOf(section, t.key)"
                                    :aria-label="`Enviar ${t.label}`"
                                    @update:model-value="toggleResourceStatus(section, resourceOf(section, t.key))"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </UiCard>
        </div>

        <UiModal :show="showSectionModal" :title="editingSection ? 'Editar categoría' : 'Nueva categoría'" size="sm" @close="showSectionModal = false">
            <form id="section-form" class="space-y-4" @submit.prevent="saveSection">
                <UiField label="Nombre" :error="sectionForm.errors.name" required><UiInput v-model="sectionForm.name" placeholder="Ej.: Carne de cuy, Pollo, General…" required autofocus /></UiField>
                <UiField label="Descripción corta" :error="sectionForm.errors.description"><UiTextarea v-model="sectionForm.description" rows="3" placeholder="Cuándo debe enviar este material la IA…" /></UiField>
            </form>
            <template #footer>
                <UiButton @click="showSectionModal = false">Cancelar</UiButton>
                <UiButton type="submit" form="section-form" variant="primary" :loading="sectionForm.processing">Guardar</UiButton>
            </template>
        </UiModal>

        <UiModal
            :show="showUploadModal"
            :title="`Subir ${activeType === 'pdf' ? 'PDF' : activeType === 'image' ? 'imagen' : 'enlace'}`"
            :description="`Categoría: ${activeSection?.name ?? ''}`"
            size="sm"
            @close="showUploadModal = false"
        >
            <form id="upload-form" class="space-y-4" @submit.prevent="saveUpload">
                <UiField label="Nombre" :error="uploadForm.errors.name"><UiInput v-model="uploadForm.name" /></UiField>
                <UiField v-if="activeType !== 'link'" label="Archivo" :error="uploadForm.errors.path">
                    <input
                        type="file"
                        :accept="activeType === 'pdf' ? '.pdf' : 'image/*'"
                        class="ui-input py-1.5 text-xs file:mr-2 file:rounded-md file:border-0 file:bg-primary-soft file:px-2 file:py-1 file:text-xs file:font-medium file:text-primary"
                        @change="(e) => (uploadForm.path = e.target.files[0])"
                    />
                </UiField>
                <UiField v-else label="Enlace o URL pública" :error="uploadForm.errors.link"><UiInput v-model="uploadForm.link" type="url" placeholder="https://youtube.com/…" /></UiField>
                <UiSwitch v-model="uploadForm.is_active" label="Activar para la IA" />
            </form>
            <template #footer>
                <UiButton @click="showUploadModal = false">Cancelar</UiButton>
                <UiButton type="submit" form="upload-form" variant="primary" :loading="uploadForm.processing">Guardar</UiButton>
            </template>
        </UiModal>

        <UiModal :show="showProductsModal" title="Productos de la categoría" :description="currentSectionForProducts?.name" size="sm" flush @close="showProductsModal = false">
            <UiEmpty v-if="!products.length" title="No hay productos" description="Regístralos primero en Productos." compact />
            <ul v-else class="max-h-[50vh] divide-y divide-line overflow-y-auto">
                <li v-for="product in products" :key="product.id" class="flex items-center justify-between gap-3 px-5 py-2.5">
                    <label :class="['flex flex-1 items-center gap-3', isProductAssignedElsewhere(product.id, currentSectionForProducts?.id) ? 'cursor-not-allowed opacity-60' : 'cursor-pointer']">
                        <input
                            type="checkbox"
                            class="ui-checkbox"
                            :checked="selectedProductIds.includes(product.id)"
                            :disabled="!!isProductAssignedElsewhere(product.id, currentSectionForProducts?.id)"
                            @change="toggleProduct(product.id)"
                        />
                        <span class="text-sm">
                            <span class="block font-medium text-fg">{{ product.nombre }}</span>
                            <span class="text-xs text-fg-subtle">{{ money(product.precio) }} / {{ product.unidad === 'kilo' ? 'kg' : 'unidad' }}</span>
                        </span>
                    </label>
                    <UiBadge v-if="isProductAssignedElsewhere(product.id, currentSectionForProducts?.id)" tone="warning" size="xs">En {{ isProductAssignedElsewhere(product.id, currentSectionForProducts?.id) }}</UiBadge>
                </li>
            </ul>
            <template #footer>
                <UiButton @click="showProductsModal = false">Cancelar</UiButton>
                <UiButton variant="primary" @click="saveProducts">Guardar selección</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
