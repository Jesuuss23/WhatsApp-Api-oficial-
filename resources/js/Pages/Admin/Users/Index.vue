<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    users: Array,
    roles: Array,
});

const showCreateModal = ref(false);
const editingUser = ref(null);
const form = useForm({
    nombre: '',
    apellido: '',
    email: '',
    password: '',
    rol_id: '',
    activo: true,
});

function openCreateModal() {
    editingUser.value = null;
    form.reset();
    form.clearErrors();
    showCreateModal.value = true;
}

function openEditModal(user) {
    editingUser.value = user;
    form.clearErrors();
    form.nombre = user.nombre ?? '';
    form.apellido = user.apellido ?? '';
    form.email = user.email;
    form.password = '';
    form.rol_id = user.rol_id ?? '';
    form.activo = !!user.activo;
    showCreateModal.value = true;
}

function closeModal() {
    showCreateModal.value = false;
}

function submit() {
    if (form.processing) return;

    if (editingUser.value) {
        form.put(route('admin.users.update', editingUser.value.id), {
            preserveScroll: true,
            onSuccess: () => closeModal(),
        });
        return;
    }

    form.post(route('admin.users.store'), {
        preserveScroll: true,
        onSuccess: () => closeModal(),
    });
}
</script>

<template>
    <Head title="Gestión de Usuarios" />

    <AuthenticatedLayout>
        <div class="py-6 sm:py-8 bg-gray-50/50 min-h-screen">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                
                <!-- Contenedor Principal -->
                <div class="bg-white overflow-hidden shadow-2xs sm:rounded-2xl border border-gray-100">
                    
                    <!-- Encabezado -->
                    <div class="p-5 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white">
                        <div>
                            <h2 class="text-xl font-bold text-gray-900 tracking-tight flex items-center gap-2">
                                <span>👥</span> Usuarios del Sistema
                            </h2>
                            <p class="text-xs text-gray-500 mt-0.5">Administra los asesores, administradores y permisos de acceso</p>
                        </div>
                        <button @click="openCreateModal"
                                class="w-full sm:w-auto bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold px-4 py-2.5 rounded-xl text-xs sm:text-sm transition-all shadow-2xs flex items-center justify-center gap-2">
                            <span>+</span>
                            <span>Nuevo Usuario</span>
                        </button>
                    </div>

                    <div class="p-4 sm:p-6">
                        
                        <!-- VISTA TABLA (Escritorio) -->
                        <div class="hidden md:block overflow-x-auto rounded-xl border border-gray-100" v-if="users && users.length > 0">
                            <table class="min-w-full text-xs text-left">
                                <thead class="bg-gray-50/80 text-gray-500 uppercase font-bold tracking-wider border-b border-gray-100">
                                    <tr>
                                        <th class="px-5 py-3.5">Usuario</th>
                                        <th class="px-5 py-3.5">Email</th>
                                        <th class="px-5 py-3.5">Rol</th>
                                        <th class="px-5 py-3.5">Estado</th>
                                        <th class="px-5 py-3.5 text-right">Última Conexión</th>
                                        <th class="px-5 py-3.5 text-right">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 bg-white">
                                    <tr v-for="user in users" :key="user.id" class="hover:bg-blue-50/20 transition-colors">
                                        
                                        <!-- Usuario / Nombre -->
                                        <td class="px-5 py-3.5 whitespace-nowrap">
                                            <div class="flex items-center gap-3">
                                                <div class="h-9 w-9 rounded-xl bg-gradient-to-tr from-blue-600 to-indigo-500 flex items-center justify-center text-white font-bold text-xs shadow-2xs">
                                                    {{ user.nombre ? user.nombre.charAt(0).toUpperCase() : 'U' }}
                                                </div>
                                                <div>
                                                    <p class="font-bold text-gray-900 text-xs">{{ user.nombre }} {{ user.apellido }}</p>
                                                </div>
                                            </div>
                                        </td>

                                        <!-- Email -->
                                        <td class="px-5 py-3.5 whitespace-nowrap font-mono text-gray-600">
                                            {{ user.email }}
                                        </td>

                                        <!-- Rol -->
                                        <td class="px-5 py-3.5 whitespace-nowrap">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-[11px] font-bold bg-gray-100 text-gray-700 border border-gray-200">
                                                👤 {{ user.rol }}
                                            </span>
                                        </td>

                                        <!-- Estado Activo/Inactivo -->
                                        <td class="px-5 py-3.5 whitespace-nowrap">
                                            <span :class="[
                                                'inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider',
                                                user.activo ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200'
                                            ]">
                                                {{ user.activo ? '● Activo' : '○ Inactivo' }}
                                            </span>
                                        </td>

                                        <!-- Última Conexión -->
                                        <td class="px-5 py-3.5 whitespace-nowrap text-right text-gray-500 font-medium">
                                            🕒 {{ user.ultima_conexion || 'Nunca' }}
                                        </td>
                                        <td class="px-5 py-3.5 whitespace-nowrap text-right">
                                            <button @click="openEditModal(user)" class="px-3 py-1.5 text-[11px] font-bold text-blue-700 bg-blue-50 hover:bg-blue-100 rounded-lg">
                                                Editar
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- VISTA TARJETAS (Móvil) -->
                        <div class="grid grid-cols-1 gap-3 md:hidden" v-if="users && users.length > 0">
                            <div v-for="user in users" :key="user.id" class="p-4 bg-white border border-gray-200/80 rounded-2xl shadow-2xs space-y-3">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="flex items-center gap-3">
                                        <div class="h-10 w-10 rounded-xl bg-gradient-to-tr from-blue-600 to-indigo-500 flex items-center justify-center text-white font-bold text-sm shadow-2xs">
                                            {{ user.nombre ? user.nombre.charAt(0).toUpperCase() : 'U' }}
                                        </div>
                                        <div>
                                            <h3 class="font-bold text-gray-900 text-sm">{{ user.nombre }} {{ user.apellido }}</h3>
                                            <p class="text-xs text-gray-500 font-mono mt-0.5">{{ user.email }}</p>
                                        </div>
                                    </div>

                                    <span :class="[
                                        'px-2 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider flex-shrink-0',
                                        user.activo ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200'
                                    ]">
                                        {{ user.activo ? 'Activo' : 'Inactivo' }}
                                    </span>
                                </div>

                                <div class="flex items-center justify-between border-t border-gray-100 pt-2.5 text-xs text-gray-500">
                                    <span>Rol: <strong class="text-gray-800">{{ user.rol }}</strong></span>
                                    <span>Última vez: <strong class="text-gray-700">{{ user.ultima_conexion || 'Nunca' }}</strong></span>
                                </div>
                                <button @click="openEditModal(user)" class="w-full py-2 text-xs font-bold text-blue-700 bg-blue-50 hover:bg-blue-100 rounded-xl">
                                    Editar usuario
                                </button>
                            </div>
                        </div>

                        <!-- Estado Vacío -->
                        <div v-if="!users || users.length === 0" class="text-center py-12 bg-gray-50/50 rounded-2xl border border-dashed border-gray-200">
                            <span class="text-4xl">👤</span>
                            <h3 class="text-base font-bold text-gray-900 mt-2">No hay usuarios registrados</h3>
                            <p class="text-xs text-gray-500 max-w-sm mx-auto mt-1">Crea nuevos usuarios para otorgar acceso a tus asesores y personal.</p>
                        </div>

                    </div>
                </div>

            </div>
        </div>

        <!-- Modal para crear usuario -->
        <div v-if="showCreateModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
            <div class="bg-white rounded-2xl p-5 sm:p-6 w-full max-w-md shadow-2xl space-y-4">
                
                <div class="flex justify-between items-center border-b border-gray-100 pb-3">
                    <h3 class="text-base font-bold text-gray-900">{{ editingUser ? 'Editar usuario' : 'Nuevo usuario del sistema' }}</h3>
                    <button @click="closeModal" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                </div>

                <form @submit.prevent="submit" class="space-y-3 text-xs">
                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Nombre</label>
                        <input v-model="form.nombre" type="text" required
                               placeholder="Ej: Jesús"
                               class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" />
                        <p v-if="form.errors.nombre" class="mt-1 text-[11px] text-red-600">{{ form.errors.nombre }}</p>
                    </div>

                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Apellido</label>
                        <input v-model="form.apellido" type="text" required
                               placeholder="Ej: Carhuancho"
                               class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" />
                        <p v-if="form.errors.apellido" class="mt-1 text-[11px] text-red-600">{{ form.errors.apellido }}</p>
                    </div>

                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Correo Electrónico</label>
                        <input v-model="form.email" type="email" required
                               placeholder="usuario@empresa.com"
                               class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" />
                        <p v-if="form.errors.email" class="mt-1 text-[11px] text-red-600">{{ form.errors.email }}</p>
                    </div>

                    <div>
                        <label class="block font-bold text-gray-700 mb-1">{{ editingUser ? 'Nueva contraseña (opcional)' : 'Contraseña' }}</label>
                        <input v-model="form.password" type="password" :required="!editingUser" autocomplete="new-password"
                               placeholder="••••••••"
                               class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" />
                        <p v-if="form.errors.password" class="mt-1 text-[11px] text-red-600">{{ form.errors.password }}</p>
                    </div>

                    <div>
                        <label class="block font-bold text-gray-700 mb-1">Rol de Usuario</label>
                        <select v-model="form.rol_id" required
                                class="w-full border border-gray-200 rounded-xl px-3 py-2 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500">
                            <option value="">Seleccionar rol</option>
                            <option v-for="role in roles" :key="role.id" :value="role.id">
                                {{ role.nombre }}
                            </option>
                        </select>
                        <p v-if="form.errors.rol_id" class="mt-1 text-[11px] text-red-600">{{ form.errors.rol_id }}</p>
                    </div>

                    <div v-if="editingUser">
                        <label class="inline-flex items-center gap-2 font-bold text-gray-700">
                            <input v-model="form.activo" type="checkbox" class="rounded text-blue-600" />
                            Usuario activo (si se desactiva, se cierra su sesión)
                        </label>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                        <button type="button" @click="closeModal"
                                class="px-4 py-2 text-xs font-bold text-gray-700 bg-gray-100 hover:bg-gray-200 rounded-xl">
                            Cancelar
                        </button>
                        <button type="submit" :disabled="form.processing"
                                class="px-4 py-2 text-xs font-bold bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white rounded-xl shadow-2xs transition-all disabled:opacity-50">
                            {{ editingUser ? 'Guardar cambios' : 'Crear usuario' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>