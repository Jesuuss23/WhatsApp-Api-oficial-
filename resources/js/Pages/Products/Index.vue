<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';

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

function openCreate() {
    editingProduct.value = null;
    form.reset();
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

function deleteProduct(id) {
    if (confirm('¿Eliminar producto?')) {
        router.delete(route('admin.products.destroy', id));
    }
}
</script>

<template>
    <Head title="Productos" />
    <AuthenticatedLayout>
        <div class="py-6 sm:py-8 bg-gray-50/50 min-h-screen">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                
                <!-- Contenedor Principal -->
                <div class="bg-white overflow-hidden shadow-2xs sm:rounded-2xl border border-gray-100">
                    
                    <!-- Encabezado -->
                    <div class="p-5 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white">
                        <div>
                            <h2 class="text-xl font-bold text-gray-900 tracking-tight flex items-center gap-2">
                                <span>📦</span> Catálogo de Productos
                            </h2>
                            <p class="text-xs text-gray-500 mt-0.5">Administra los precios, unidades de medida y descripciones para cotizaciones</p>
                        </div>
                        <button @click="openCreate" 
                                class="w-full sm:w-auto bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold px-4 py-2.5 rounded-xl text-xs sm:text-sm transition-all shadow-2xs flex items-center justify-center gap-2">
                            <span>+</span>
                            <span>Nuevo Producto</span>
                        </button>
                    </div>

                    <div class="p-4 sm:p-6">
                        
                        <!-- VISTA TABLA (Escritorio) -->
                        <div class="hidden md:block overflow-x-auto rounded-xl border border-gray-100" v-if="products.length > 0">
                            <table class="min-w-full text-xs text-left">
                                <thead class="bg-gray-50/80 text-gray-500 uppercase font-bold tracking-wider border-b border-gray-100">
                                    <tr>
                                        <th class="px-5 py-3.5">Nombre</th>
                                        <th class="px-5 py-3.5">Unidad</th>
                                        <th class="px-5 py-3.5">Precio (S/)</th>
                                        <th class="px-5 py-3.5">Descripción</th>
                                        <th class="px-5 py-3.5 text-right">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 bg-white">
                                    <tr v-for="product in products" :key="product.id" class="hover:bg-blue-50/20 transition-colors">
                                        <td class="px-5 py-3.5 font-bold text-gray-900 text-sm">
                                            {{ product.nombre }}
                                        </td>
                                        <td class="px-5 py-3.5">
                                            <span :class="[
                                                'inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-bold uppercase tracking-wider',
                                                product.unidad === 'kilo' ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-blue-50 text-blue-700 border border-blue-200'
                                            ]">
                                                {{ product.unidad === 'kilo' ? '⚖️ Kg' : '📦 Unidad' }}
                                            </span>
                                        </td>
                                        <td class="px-5 py-3.5 font-mono font-extrabold text-emerald-600 text-sm">
                                            S/ {{ product.precio }}
                                        </td>
                                        <td class="px-5 py-3.5 text-gray-500 max-w-xs truncate">
                                            {{ product.descripcion || '-' }}
                                        </td>
                                        <td class="px-5 py-3.5 text-right font-medium">
                                            <div class="flex items-center justify-end gap-1.5">
                                                <button @click="openEdit(product)" class="p-1.5 text-gray-600 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition" title="Editar">
                                                    ✏️
                                                </button>
                                                <button @click="deleteProduct(product.id)" class="p-1.5 text-gray-600 hover:text-red-600 hover:bg-red-50 rounded-lg transition" title="Eliminar">
                                                    🗑️
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- VISTA TARJETAS (Móvil) -->
                        <div class="grid grid-cols-1 gap-3 md:hidden" v-if="products.length > 0">
                            <div v-for="product in products" :key="product.id" class="p-4 bg-white border border-gray-200/80 rounded-2xl shadow-2xs space-y-2.5">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <h3 class="font-bold text-gray-900 text-sm">{{ product.nombre }}</h3>
                                        <p class="text-xs text-gray-500 mt-0.5 leading-relaxed">{{ product.descripcion || 'Sin descripción' }}</p>
                                    </div>
                                    <span :class="[
                                        'px-2 py-0.5 rounded-md text-[10px] font-bold uppercase tracking-wider flex-shrink-0',
                                        product.unidad === 'kilo' ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-blue-50 text-blue-700 border border-blue-200'
                                    ]">
                                        {{ product.unidad === 'kilo' ? 'Kg' : 'Unidad' }}
                                    </span>
                                </div>

                                <div class="flex items-center justify-between border-t border-gray-100 pt-2.5">
                                    <span class="text-xs text-gray-500 font-medium">Precio unitario:</span>
                                    <span class="font-mono text-emerald-600 font-extrabold text-sm">S/ {{ product.precio }}</span>
                                </div>

                                <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                                    <button @click="openEdit(product)" class="px-3 py-1 text-xs font-bold bg-blue-50 text-blue-600 rounded-lg">Editar</button>
                                    <button @click="deleteProduct(product.id)" class="px-3 py-1 text-xs font-bold bg-red-50 text-red-600 rounded-lg">Eliminar</button>
                                </div>
                            </div>
                        </div>

                        <!-- Estado Vacío -->
                        <div v-if="products.length === 0" class="text-center py-12 bg-gray-50/50 rounded-2xl border border-dashed border-gray-200">
                            <span class="text-4xl">🏷️</span>
                            <h3 class="text-base font-bold text-gray-900 mt-2">No hay productos registrados</h3>
                            <p class="text-xs text-gray-500 max-w-sm mx-auto mt-1">Empieza registrando los productos que ofreces para integrarlos con las cotizaciones del sistema.</p>
                        </div>

                    </div>
                </div>

            </div>
        </div>

        <!-- Modal Crear / Editar -->
        <div v-if="showModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
            <div class="bg-white rounded-2xl max-w-md w-full p-5 sm:p-6 shadow-2xl space-y-4">
                
                <div class="flex justify-between items-center border-b border-gray-100 pb-3">
                    <h3 class="text-base font-bold text-gray-900">{{ editingProduct ? 'Editar' : 'Nuevo' }} Producto</h3>
                    <button @click="closeModal" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                </div>

                <div class="space-y-3">
                    <div>
                        <label class="font-bold text-xs text-gray-700 block mb-1">Nombre del producto</label>
                        <input v-model="form.nombre" type="text" class="w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" placeholder="Ej: Carne de Cuy Entero" required />
                    </div>
                    <div>
                        <label class="font-bold text-xs text-gray-700 block mb-1">Unidad de medida</label>
                        <select v-model="form.unidad" class="w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500">
                            <option value="kilo">Kilo (Kg)</option>
                            <option value="unidad">Unidad</option>
                        </select>
                    </div>
                    <div>
                        <label class="font-bold text-xs text-gray-700 block mb-1">Precio unitario (S/)</label>
                        <input v-model.number="form.precio" type="number" step="0.01" class="w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" placeholder="0.00" required />
                    </div>
                    <div>
                        <label class="font-bold text-xs text-gray-700 block mb-1">Descripción (opcional)</label>
                        <textarea v-model="form.descripcion" rows="2" class="w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" placeholder="Detalles comerciales del producto..."></textarea>
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                    <button @click="closeModal" class="bg-gray-100 hover:bg-gray-200 px-4 py-2 rounded-xl text-xs font-bold text-gray-700">Cancelar</button>
                    <button @click="save" class="bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white px-4 py-2 rounded-xl text-xs font-bold shadow-2xs transition-all">Guardar</button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>