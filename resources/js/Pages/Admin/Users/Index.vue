<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Pencil, Search, ShieldCheck, UserPlus, Users } from 'lucide-vue-next';
import { PageHeader, UiAvatar, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSelect, UiSwitch, UiTable } from '@/Components/ui';

const props = defineProps({
    users: Array,
    roles: Array,
});

const search = ref('');
const visible = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return props.users || [];
    return (props.users || []).filter((u) => `${u.nombre} ${u.apellido} ${u.email} ${u.rol}`.toLowerCase().includes(q));
});
const roleOptions = computed(() => props.roles.map((r) => ({ value: r.id, label: r.nombre })));
const fullName = (u) => `${u.nombre ?? ''} ${u.apellido ?? ''}`.trim() || u.email;

const showCreateModal = ref(false);
const editingUser = ref(null);
const form = useForm({
    nombre: '',
    apellido: '',
    email: '',
    password: '',
    rol_id: null,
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
    form.rol_id = user.rol_id ?? null;
    form.activo = !!user.activo;
    showCreateModal.value = true;
}

function resetTwoFactor(user) {
    if (confirm(`¿Restablecer la verificación en dos pasos de ${fullName(user)}? Deberá configurarla de nuevo al entrar.`)) {
        router.delete(route('admin.users.two-factor.reset', user.id), { preserveScroll: true, onSuccess: () => closeModal() });
    }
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
    <AuthenticatedLayout title="Usuarios">
        <PageHeader title="Usuarios" description="Asesores, repartidores y administradores con acceso al sistema.">
            <UiButton variant="primary" :icon="UserPlus" @click="openCreateModal">Nuevo usuario</UiButton>
        </PageHeader>

        <UiCard :padded="false">
            <div v-if="users?.length" class="border-b border-line p-4">
                <UiInput v-model="search" :icon="Search" placeholder="Buscar por nombre, correo o rol…" class="max-w-sm" />
            </div>

            <UiEmpty v-if="!users?.length" :icon="Users" title="No hay usuarios registrados" description="Crea usuarios para dar acceso a tus asesores y personal." />
            <UiEmpty v-else-if="!visible.length" :icon="Search" title="Sin resultados" compact />

            <template v-else>
                <div class="hidden md:block">
                    <UiTable>
                        <thead>
                            <tr><th>Usuario</th><th>Rol</th><th>Estado</th><th>2 pasos</th><th class="text-right">Última conexión</th><th class="w-16"></th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="user in visible" :key="user.id">
                                <td>
                                    <div class="flex items-center gap-3">
                                        <UiAvatar :name="fullName(user)" size="sm" />
                                        <div class="min-w-0">
                                            <p class="font-medium text-fg">{{ fullName(user) }}</p>
                                            <p class="truncate text-xs text-fg-subtle">{{ user.email }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td><UiBadge>{{ user.rol }}</UiBadge></td>
                                <td><UiBadge :tone="user.activo ? 'success' : 'neutral'" dot>{{ user.activo ? 'Activo' : 'Inactivo' }}</UiBadge></td>
                                <td><UiBadge v-if="user.two_factor" tone="success" size="xs" :icon="ShieldCheck">Activa</UiBadge><span v-else class="text-xs text-fg-subtle">No</span></td>
                                <td class="whitespace-nowrap text-right text-fg-subtle">{{ user.ultima_conexion || 'Nunca' }}</td>
                                <td class="text-right"><UiButton v-if="user.editable" size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openEditModal(user)" /><span v-else class="text-2xs text-fg-subtle" title="Solo el Superadministrador edita administradores">Solo lectura</span></td>
                            </tr>
                        </tbody>
                    </UiTable>
                </div>

                <ul class="divide-y divide-line md:hidden">
                    <li v-for="user in visible" :key="user.id">
                        <button type="button" class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-subtle disabled:cursor-default disabled:hover:bg-transparent" :disabled="!user.editable" @click="openEditModal(user)">
                            <UiAvatar :name="fullName(user)" />
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium text-fg">{{ fullName(user) }}</p>
                                <p class="truncate text-xs text-fg-subtle">{{ user.rol }} · {{ user.ultima_conexion || 'Nunca conectado' }}</p>
                            </div>
                            <UiBadge :tone="user.activo ? 'success' : 'neutral'" size="xs" dot>{{ user.activo ? 'Activo' : 'Inactivo' }}</UiBadge>
                        </button>
                    </li>
                </ul>
            </template>
        </UiCard>

        <UiModal :show="showCreateModal" :title="editingUser ? 'Editar usuario' : 'Nuevo usuario'" size="sm" @close="closeModal">
            <form id="user-form" class="space-y-4" @submit.prevent="submit">
                <div class="grid grid-cols-2 gap-3">
                    <UiField label="Nombre" :error="form.errors.nombre" required><UiInput v-model="form.nombre" required autofocus /></UiField>
                    <UiField label="Apellido" :error="form.errors.apellido" required><UiInput v-model="form.apellido" required /></UiField>
                </div>
                <UiField label="Correo electrónico" :error="form.errors.email" required>
                    <UiInput v-model="form.email" type="email" required placeholder="usuario@empresa.com" />
                </UiField>
                <UiField :label="editingUser ? 'Nueva contraseña (opcional)' : 'Contraseña'" :error="form.errors.password" :required="!editingUser">
                    <UiInput v-model="form.password" type="password" :required="!editingUser" autocomplete="new-password" placeholder="••••••••" />
                </UiField>
                <UiField label="Rol" :error="form.errors.rol_id" required>
                    <UiSelect v-model="form.rol_id" :options="roleOptions" placeholder="Seleccionar rol" required />
                </UiField>
                <UiSwitch v-if="editingUser" v-model="form.activo" label="Usuario activo" description="Si lo desactivas, se cierra su sesión." />
                <div v-if="editingUser?.two_factor" class="flex items-center justify-between gap-3 rounded-lg border border-line p-3 text-sm">
                    <span class="text-fg-muted">Verificación en dos pasos activa. Si perdió el celular, restablécela.</span>
                    <UiButton size="xs" variant="danger-soft" @click="resetTwoFactor(editingUser)">Restablecer</UiButton>
                </div>
            </form>
            <template #footer>
                <UiButton @click="closeModal">Cancelar</UiButton>
                <UiButton type="submit" form="user-form" variant="primary" :loading="form.processing">{{ editingUser ? 'Guardar cambios' : 'Crear usuario' }}</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
