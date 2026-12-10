<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useForm, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Cloud, FileSpreadsheet, Lock, Package, Pencil, Plus, Search, Trash2 } from 'lucide-vue-next';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSelect, UiTable, UiTabs, UiTextarea } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    products: Array,
    units: { type: Array, default: () => [] },
    states: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
});

const showModal = ref(false);
const editingProduct = ref(null);

const form = useForm({
    sku: '',
    categoria: '',
    nombre: '',
    presentacion: '',
    unidad_medida: 'kg',
    precio: 0,
    descripcion: '',
    estado: 'activo',
    stock: '',
});

const status = ref('all');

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
        if (status.value !== 'all' && (p.estado || 'activo') !== status.value) return false;
        return !q || p.nombre.toLowerCase().includes(q) || (p.sku || '').toLowerCase().includes(q) || (p.descripcion || '').toLowerCase().includes(q) || (p.categoria || '').toLowerCase().includes(q);
    });
});

const statusOptions = computed(() => [
    { value: 'all', label: 'Todos' },
    ...props.states.map((s) => ({ value: s.value, label: s.label, count: props.products.filter((p) => (p.estado || 'activo') === s.value).length || null })),
]);
const unitShort = (p) => ({ kg: 'kg', g: 'g', unidad: 'und.', paquete: 'paq.', caja: 'caja', litro: 'L' })[p.unidad_medida] ?? (p.unidad === 'kilo' ? 'kg' : 'und.');
const unitLabel = (p) => props.units.find((u) => u.value === p.unidad_medida)?.label ?? (p.unidad === 'kilo' ? 'kg' : 'Unidad');
const stateTone = { activo: 'success', inactivo: 'neutral', agotado: 'danger' };
const stateLabel = (p) => props.states.find((s) => s.value === (p.estado || 'activo'))?.label ?? 'Activo';

function stockLabel(p) {
    if (p.stock === null || p.stock === undefined) return null;
    const n = Number(p.stock);
    if (n <= 0) return { tone: 'danger', text: 'Agotado' };
    return { tone: n < 5 ? 'warning' : 'success', text: `${Number.isInteger(n) ? n : n.toFixed(2)} ${unitShort(p)}` };
}

function openCreate() {
    editingProduct.value = null;
    form.reset();
    form.clearErrors();
    showModal.value = true;
}

function openEdit(product) {
    editingProduct.value = product;
    form.clearErrors();
    form.sku = product.sku || '';
    form.categoria = product.categoria || '';
    form.nombre = product.nombre;
    form.presentacion = product.presentacion || '';
    form.unidad_medida = product.unidad_medida || (product.unidad === 'kilo' ? 'kg' : 'unidad');
    form.precio = product.precio;
    form.descripcion = product.descripcion || '';
    form.estado = product.estado || 'activo';
    form.stock = product.stock === null || product.stock === undefined ? '' : Number(product.stock);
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
            <UiButton :href="route('admin.products.import')" :icon="FileSpreadsheet">Importar desde Excel</UiButton>
            <UiButton variant="primary" :icon="Plus" @click="openCreate">Nuevo producto</UiButton>
        </PageHeader>

        <UiCard :padded="false">
            <div v-if="products.length" class="flex flex-col gap-3 border-b border-line p-4 sm:flex-row sm:items-center sm:justify-between">
                <UiInput v-model="search" :icon="Search" placeholder="Buscar producto o categoría…" class="sm:max-w-sm" />
                <div class="flex flex-wrap gap-2">
                    <UiTabs v-model="status" :options="statusOptions" size="sm" />
                    <UiTabs v-if="externalCount" v-model="origin" :options="origins" size="sm" />
                </div>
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
                            <tr><th>SKU</th><th>Producto</th><th>Presentación</th><th>Unidad</th><th class="text-right">Precio (S/)</th><th>Estado</th><th>Stock</th><th class="w-24"></th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="product in visible" :key="product.id" :class="!product.activo && 'opacity-60'">
                                <td class="whitespace-nowrap font-mono text-xs text-fg-muted">{{ product.sku || '—' }}</td>
                                <td>
                                    <div class="flex items-center gap-3">
                                        <img v-if="product.imagen_url" :src="product.imagen_url" alt="" loading="lazy" @error="$event.target.style.display = 'none'" class="h-9 w-9 shrink-0 rounded-md border border-line object-cover" />
                                        <div class="min-w-0">
                                            <p class="font-medium text-fg">{{ product.nombre }}</p>
                                            <p v-if="product.is_external || product.categoria" class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-fg-subtle">
                                                <UiBadge v-if="product.is_external" tone="accent" size="xs" :icon="Cloud">{{ product.catalog_source?.name || 'Externo' }}</UiBadge>
                                                <span v-if="product.categoria">{{ product.categoria }}</span>
                                            </p>
                                            <p v-if="product.descripcion" class="mt-0.5 max-w-xs truncate text-xs text-fg-subtle" :title="product.descripcion">{{ product.descripcion }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-fg-muted">{{ product.presentacion || '—' }}</td>
                                <td><UiBadge :tone="product.unidad === 'kilo' ? 'warning' : 'info'" size="xs">{{ unitLabel(product) }}</UiBadge></td>
                                <td class="text-right font-medium tabular-nums text-fg">{{ money(product.precio) }}</td>
                                <td><UiBadge :tone="stateTone[product.estado || 'activo']" size="xs">{{ stateLabel(product) }}</UiBadge></td>
                                <td>
                                    <UiBadge v-if="stockLabel(product)" :tone="stockLabel(product).tone" size="xs">{{ stockLabel(product).text }}</UiBadge>
                                    <span v-else class="text-xs text-fg-subtle">Sin control</span>
                                </td>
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
                            <p class="font-medium text-fg">{{ product.nombre }}<span v-if="product.presentacion" class="font-normal text-fg-subtle"> · {{ product.presentacion }}</span></p>
                            <p v-if="product.sku || product.categoria" class="text-xs text-fg-subtle"><span v-if="product.sku" class="font-mono">{{ product.sku }}</span><span v-if="product.sku && product.categoria"> · </span>{{ product.categoria }}</p>
                            <p class="my-1 flex flex-wrap gap-1.5">
                                <UiBadge :tone="stateTone[product.estado || 'activo']" size="xs">{{ stateLabel(product) }}</UiBadge>
                                <UiBadge v-if="product.is_external" tone="accent" size="xs" :icon="Cloud">{{ product.catalog_source?.name || 'Externo' }}</UiBadge>
                                <UiBadge v-if="stockLabel(product)" :tone="stockLabel(product).tone" size="xs">{{ stockLabel(product).text }}</UiBadge>
                            </p>
                            <p class="line-clamp-2 text-xs text-fg-subtle">{{ product.descripcion || 'Sin descripción' }}</p>
                            <p class="mt-1 text-sm font-medium tabular-nums text-fg">{{ money(product.precio) }} <span class="text-xs font-normal text-fg-subtle">/ {{ unitShort(product) }}</span></p>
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

        <UiModal :show="showModal" :title="editingProduct ? 'Editar producto' : 'Nuevo producto'" size="md" @close="closeModal">
            <form id="product-form" class="space-y-4" @submit.prevent="save">
                <div class="grid grid-cols-2 gap-3">
                    <UiField label="Código SKU" :error="form.errors.sku" :required="!editingProduct || !!editingProduct.sku">
                        <UiInput v-model="form.sku" placeholder="Ej.: CUY-001" class="font-mono uppercase" :required="!editingProduct || !!editingProduct.sku" autofocus />
                    </UiField>
                    <UiField label="Categoría" :error="form.errors.categoria">
                        <UiInput v-model="form.categoria" list="product-categories" placeholder="Ej.: Carnes" />
                        <datalist id="product-categories"><option v-for="c in categories" :key="c" :value="c" /></datalist>
                    </UiField>
                </div>
                <UiField label="Producto" :error="form.errors.nombre" required>
                    <UiInput v-model="form.nombre" placeholder="Ej.: Carne de cuy entero" required />
                </UiField>
                <div class="grid grid-cols-2 gap-3">
                    <UiField label="Peso / Presentación" :error="form.errors.presentacion">
                        <UiInput v-model="form.presentacion" placeholder="Ej.: 1 kg, 500 g, bolsa x 6" />
                    </UiField>
                    <UiField label="Unidad de medida" :error="form.errors.unidad_medida" required><UiSelect v-model="form.unidad_medida" :options="units" /></UiField>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <UiField label="Precio (S/)" :error="form.errors.precio" required><UiInput v-model.number="form.precio" type="number" step="0.01" min="0" required /></UiField>
                    <UiField label="Estado" :error="form.errors.estado" required><UiSelect v-model="form.estado" :options="states" /></UiField>
                    <UiField label="Stock disponible" :error="form.errors.stock" :hint="form.unidad_medida === 'kg' ? 'En kilos, por ejemplo 12,5. Vacío = no se controla stock.' : 'Cantidad entera. Vacío = no se controla stock.'">
                        <UiInput v-model="form.stock" type="number" min="0" :step="form.unidad_medida === 'kg' ? '0.001' : '1'" placeholder="Sin control" />
                    </UiField>
                </div>
                <p class="text-xs text-fg-subtle">Por kilogramo se vende con decimales (1,5 kg); las demás unidades, en cantidades enteras. «Agotado» se sigue viendo, pero la IA no lo ofrece ni entra a pedidos; «Inactivo» se oculta.</p>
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
