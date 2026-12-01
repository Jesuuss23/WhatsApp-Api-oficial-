<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useForm, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Package, Pencil, Plus, Search, Trash2 } from 'lucide-vue-next';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSelect, UiTable, UiTextarea } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    products: Array,
});

const showModal = ref(false);
const editingProduct = ref(null);

const form = useForm({
    nombre: '',
    unidad: 'kilo',
    precio: 0,
    descripcion: '',
});

const search = ref('');
const visible = computed(() => {
    const q = search.value.trim().toLowerCase();
    return q ? props.products.filter((p) => p.nombre.toLowerCase().includes(q) || (p.descripcion || '').toLowerCase().includes(q)) : props.products;
});
const units = [{ value: 'kilo', label: 'Kilo (kg)' }, { value: 'unidad', label: 'Unidad' }];

function openCreate() {
    editingProduct.value = null;
    form.reset();
    form.clearErrors();
    showModal.value = true;
}

function openEdit(product) {
    editingProduct.value = product;
    form.nombre = product.nombre;
    form.unidad = product.unidad;
    form.precio = product.precio;
    form.descripcion = product.descripcion;
    showModal.value = true;
}

function closeModal() {
    showModal.value = false;
}

function save() {
    if (editingProduct.value) {
        form.put(route('admin.products.update', editingProduct.value.id), {
            onSuccess: () => closeModal(),
        });
    } else {
        form.post(route('admin.products.store'), {
            onSuccess: () => closeModal(),
        });
    }
}

function deleteProduct(product) {
    if (confirm(`¿Eliminar “${product.nombre}”? La IA dejará de ofrecerlo.`)) {
        router.delete(route('admin.products.destroy', product.id), { preserveScroll: true });
    }
}
</script>

<template>
    <AuthenticatedLayout title="Productos">
        <PageHeader title="Productos" description="Precios, unidades y descripciones que usan la IA y los asesores para cotizar.">
            <UiButton variant="primary" :icon="Plus" @click="openCreate">Nuevo producto</UiButton>
        </PageHeader>

        <UiCard :padded="false">
            <div v-if="products.length" class="border-b border-line p-4">
                <UiInput v-model="search" :icon="Search" placeholder="Buscar producto…" class="max-w-sm" />
            </div>

            <UiEmpty v-if="!products.length" :icon="Package" title="No hay productos registrados" description="Registra lo que vendes para que la IA pueda cotizar y armar pedidos.">
                <UiButton variant="primary" :icon="Plus" @click="openCreate">Agregar el primero</UiButton>
            </UiEmpty>
            <UiEmpty v-else-if="!visible.length" :icon="Search" title="Sin resultados" compact />

            <template v-else>
                <!-- Escritorio -->
                <div class="hidden md:block">
                    <UiTable>
                        <thead>
                            <tr><th>Nombre</th><th>Unidad</th><th class="text-right">Precio</th><th>Descripción</th><th class="w-24"></th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="product in visible" :key="product.id">
                                <td class="font-medium text-fg">{{ product.nombre }}</td>
                                <td><UiBadge :tone="product.unidad === 'kilo' ? 'warning' : 'info'" size="xs">{{ product.unidad === 'kilo' ? 'kg' : 'Unidad' }}</UiBadge></td>
                                <td class="text-right font-medium tabular-nums text-fg">{{ money(product.precio) }}</td>
                                <td class="max-w-xs truncate text-fg-muted">{{ product.descripcion || '—' }}</td>
                                <td class="text-right">
                                    <div class="inline-flex gap-1">
                                        <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openEdit(product)" />
                                        <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deleteProduct(product)" />
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </UiTable>
                </div>

                <!-- Celular -->
                <ul class="divide-y divide-line md:hidden">
                    <li v-for="product in visible" :key="product.id" class="flex items-start gap-3 px-4 py-3">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-fg">{{ product.nombre }}</p>
                            <p class="line-clamp-2 text-xs text-fg-subtle">{{ product.descripcion || 'Sin descripción' }}</p>
                            <p class="mt-1 text-sm font-medium tabular-nums text-fg">{{ money(product.precio) }} <span class="text-xs font-normal text-fg-subtle">/ {{ product.unidad === 'kilo' ? 'kg' : 'unidad' }}</span></p>
                        </div>
                        <UiButton size="sm" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openEdit(product)" />
                        <UiButton size="sm" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deleteProduct(product)" />
                    </li>
                </ul>
            </template>
        </UiCard>

        <UiModal :show="showModal" :title="editingProduct ? 'Editar producto' : 'Nuevo producto'" size="sm" @close="closeModal">
            <form id="product-form" class="space-y-4" @submit.prevent="save">
                <UiField label="Nombre del producto" :error="form.errors.nombre" required>
                    <UiInput v-model="form.nombre" placeholder="Ej.: Carne de cuy entero" required autofocus />
                </UiField>
                <div class="grid grid-cols-2 gap-3">
                    <UiField label="Unidad" :error="form.errors.unidad"><UiSelect v-model="form.unidad" :options="units" /></UiField>
                    <UiField label="Precio (S/)" :error="form.errors.precio" required><UiInput v-model.number="form.precio" type="number" step="0.01" min="0" required /></UiField>
                </div>
                <UiField label="Descripción (opcional)" :error="form.errors.descripcion">
                    <UiTextarea v-model="form.descripcion" rows="2" placeholder="Detalles que la IA puede mencionar al cliente…" />
                </UiField>
            </form>
            <template #footer>
                <UiButton @click="closeModal">Cancelar</UiButton>
                <UiButton type="submit" form="product-form" variant="primary" :loading="form.processing">Guardar</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
