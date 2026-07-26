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
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-4 border-b flex justify-between items-center">
                        <h2 class="text-lg font-semibold">Productos</h2>
                        <button @click="openCreate" class="bg-blue-500 text-white px-4 py-2 rounded text-sm">+ Nuevo producto</button>
                    </div>

                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left font-medium text-gray-500 uppercase">Nombre</th>
                                <th class="px-6 py-3 text-left font-medium text-gray-500 uppercase">Unidad</th>
                                <th class="px-6 py-3 text-left font-medium text-gray-500 uppercase">Precio (S/)</th>
                                <th class="px-6 py-3 text-left font-medium text-gray-500 uppercase">Descripción</th>
                                <th class="px-6 py-3 text-right font-medium text-gray-500 uppercase">Acciones</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr v-for="product in products" :key="product.id">
                                <td class="px-6 py-4">{{ product.nombre }}</td>
                                <td class="px-6 py-4">{{ product.unidad === 'kilo' ? 'Kg' : 'Unidad' }}</td>
                                <td class="px-6 py-4">S/ {{ product.precio }}</td>
                                <td class="px-6 py-4 text-gray-500">{{ product.descripcion || '-' }}</td>
                                <td class="px-6 py-4 text-right">
                                    <button @click="openEdit(product)" class="text-blue-600 hover:underline mr-2">Editar</button>
                                    <button @click="deleteProduct(product.id)" class="text-red-600 hover:underline">Eliminar</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <div v-if="products.length === 0" class="p-8 text-center text-gray-500">No hay productos registrados.</div>
                </div>
            </div>
        </div>

        <!-- Modal crear/editar -->
        <div v-if="showModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
            <div class="bg-white rounded-xl max-w-md w-full p-6 shadow-2xl space-y-4">
                <h3 class="text-lg font-bold">{{ editingProduct ? 'Editar' : 'Nuevo' }} producto</h3>
                <div>
                    <label class="font-semibold text-xs">Nombre</label>
                    <input v-model="form.nombre" type="text" class="w-full border rounded p-2 mt-1 text-xs" required />
                </div>
                <div>
                    <label class="font-semibold text-xs">Unidad</label>
                    <select v-model="form.unidad" class="w-full border rounded p-2 mt-1 text-xs">
                        <option value="kilo">Kilo</option>
                        <option value="unidad">Unidad</option>
                    </select>
                </div>
                <div>
                    <label class="font-semibold text-xs">Precio (S/)</label>
                    <input v-model.number="form.precio" type="number" step="0.01" class="w-full border rounded p-2 mt-1 text-xs" required />
                </div>
                <div>
                    <label class="font-semibold text-xs">Descripción</label>
                    <textarea v-model="form.descripcion" rows="2" class="w-full border rounded p-2 mt-1 text-xs"></textarea>
                </div>
                <div class="flex justify-end gap-2">
                    <button @click="closeModal" class="bg-gray-200 px-4 py-2 rounded text-xs">Cancelar</button>
                    <button @click="save" class="bg-blue-500 text-white px-4 py-2 rounded text-xs">Guardar</button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>