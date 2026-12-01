<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useForm, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Cloud, Lock, Package, Pencil, Plus, Search, Trash2 } from 'lucide-vue-next';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSelect, UiTable, UiTabs, UiTextarea } from '@/Components/ui';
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
const origin = ref('all');
const externalCount = computed(() => props.products.filter((p) => p.is_external).length);
const origins = computed(() => [
    { value: 'all', label: 'Todos', count: props.products.length },
    { value: 'local', label: 'Propios', count: props.products.length - externalCount.value },
    { value: 'external', label: 'Externos', count: externalCount.value },
]);
const visible = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.products.filter((p) => {
        if (origin.value === 'local' && p.is_external) return false;
        if (origin.value === 'external' && !p.is_external) return false;
        return !q || p.nombre.toLowerCase().includes(q) || (p.descripcion || '').toLowerCase().includes(q) || (p.categoria || '').toLowerCase().includes(q);
    });
});

function stockLabel(p) {
    if (p.stock === null || p.stock === undefined) return null;
    const n = Number(p.stock);
    if (n <= 0) return { tone: 'danger', text: 'Agotado' };
    return { tone: n < 5 ? 'warning' : 'success', text: `${Number.isInteger(n) ? n : n.toFixed(2)} ${p.unidad === 'kilo' ? 'kg' : 'und.'}` };
}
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
        <PageHeader title="Productos" description="Precios, stock y descripciones que usan la IA y los asesores para cotizar. Los del catálogo externo se actualizan solos.">
            <UiButton variant="primary" :icon="Plus" @click="openCreate">Nuevo producto</UiButton>
        </PageHeader>

        <UiCard :padded="false">
            <div v-if="products.length" class="flex flex-col gap-3 border-b border-line p-4 sm:flex-row sm:items-center sm:justify-between">
                <UiInput v-model="search" :icon="Search" placeholder="Buscar producto o categoría…" class="sm:max-w-sm" />
                <UiTabs v-if="externalCount" v-model="origin" :options="origins" />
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
                            <tr><th>Nombre</th><th>Unidad</th><th class="text-right">Precio</th><th>Stock</th><th>Descripción</th><th class="w-24"></th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="product in visible" :key="product.id" :class="!product.activo && 'opacity-60'">
                                <td>
                                    <div class="flex items-center gap-3">
                                        <img v-if="product.imagen_url" :src="product.imagen_url" alt="" loading="lazy" @error="$event.target.style.display = 'none'" class="h-9 w-9 shrink-0 rounded-md border border-line object-cover" />
                                        <div class="min-w-0">
                                            <p class="font-medium text-fg">{{ product.nombre }}</p>
                                            <p v-if="product.is_external || product.categoria || !product.activo" class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-fg-subtle">
                                                <UiBadge v-if="product.is_external" tone="accent" size="xs" :icon="Cloud">{{ product.catalog_source?.name || 'Externo' }}</UiBadge>
                                                <span v-if="product.categoria">{{ product.categoria }}</span>
                                                <UiBadge v-if="!product.activo" size="xs">Inactivo</UiBadge>
                                            </p>
                                        </div>
                                    </div>
                                </td>
                                <td><UiBadge :tone="product.unidad === 'kilo' ? 'warning' : 'info'" size="xs">{{ product.unidad === 'kilo' ? 'kg' : 'Unidad' }}</UiBadge></td>
                                <td class="text-right font-medium tabular-nums text-fg">{{ money(product.precio) }}</td>
                                <td>
                                    <UiBadge v-if="stockLabel(product)" :tone="stockLabel(product).tone" size="xs">{{ stockLabel(product).text }}</UiBadge>
                                    <span v-else class="text-xs text-fg-subtle">Sin control</span>
                                </td>
                                <td class="max-w-xs truncate text-fg-muted">{{ product.descripcion || '—' }}</td>
                                <td class="text-right">
                                    <span v-if="product.is_external" class="inline-flex items-center gap-1 whitespace-nowrap text-xs text-fg-subtle" title="Se edita en el sistema de origen"><Lock class="h-3.5 w-3.5" /> Solo lectura</span>
                                    <div v-else class="inline-flex gap-1">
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
                    <li v-for="product in visible" :key="product.id" :class="['flex items-start gap-3 px-4 py-3', !product.activo && 'opacity-60']">
                        <img v-if="product.imagen_url" :src="product.imagen_url" alt="" loading="lazy" @error="$event.target.style.display = 'none'" class="h-12 w-12 shrink-0 rounded-md border border-line object-cover" />
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-fg">{{ product.nombre }}</p>
                            <p v-if="product.is_external || stockLabel(product)" class="my-1 flex flex-wrap gap-1.5">
                                <UiBadge v-if="product.is_external" tone="accent" size="xs" :icon="Cloud">{{ product.catalog_source?.name || 'Externo' }}</UiBadge>
                                <UiBadge v-if="stockLabel(product)" :tone="stockLabel(product).tone" size="xs">{{ stockLabel(product).text }}</UiBadge>
                            </p>
                            <p class="line-clamp-2 text-xs text-fg-subtle">{{ product.descripcion || 'Sin descripción' }}</p>
                            <p class="mt-1 text-sm font-medium tabular-nums text-fg">{{ money(product.precio) }} <span class="text-xs font-normal text-fg-subtle">/ {{ product.unidad === 'kilo' ? 'kg' : 'unidad' }}</span></p>
                        </div>
                        <Lock v-if="product.is_external" class="mt-1 h-4 w-4 shrink-0 text-fg-subtle" aria-label="Solo lectura" />
                        <template v-else>
                            <UiButton size="sm" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openEdit(product)" />
                            <UiButton size="sm" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deleteProduct(product)" />
                        </template>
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
