<script setup>
import { ref } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { Monitor, Moon, Sun } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiButton, UiCard, UiField, UiInput } from '@/Components/ui';
import { useTheme } from '@/composables/useTheme';

const user = usePage().props.auth.user;
const { theme, setTheme } = useTheme();

const profile = useForm({ name: user.name, email: user.email });
const password = useForm({ current_password: '', password: '', password_confirmation: '' });
const passwordInput = ref(null);
const currentInput = ref(null);

function savePassword() {
    password.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => password.reset(),
        onError: () => {
            if (password.errors.password) {
                password.reset('password', 'password_confirmation');
                passwordInput.value?.focus();
            }
            if (password.errors.current_password) {
                password.reset('current_password');
                currentInput.value?.focus();
            }
        },
    });
}

const themes = [
    { value: 'light', label: 'Claro', icon: Sun },
    { value: 'dark', label: 'Oscuro', icon: Moon },
    { value: 'system', label: 'Como el sistema', icon: Monitor },
];
</script>

<template>
    <AuthenticatedLayout title="Mi perfil">
        <div class="mx-auto max-w-2xl">
            <PageHeader title="Mi perfil" description="Tus datos de acceso y preferencias de pantalla." />
            <div class="space-y-6">
                <UiCard title="Datos de la cuenta">
                    <form id="profile" class="space-y-4" @submit.prevent="profile.patch(route('profile.update'), { preserveScroll: true })">
                        <UiField label="Nombre" for="name" :error="profile.errors.name">
                            <UiInput id="name" v-model="profile.name" required autocomplete="name" />
                        </UiField>
                        <UiField label="Correo" for="email" :error="profile.errors.email">
                            <UiInput id="email" v-model="profile.email" type="email" required autocomplete="username" />
                        </UiField>
                    </form>
                    <template #footer>
                        <span v-if="profile.recentlySuccessful" class="mr-auto text-xs text-success">Guardado.</span>
                        <UiButton type="submit" form="profile" variant="primary" :loading="profile.processing">Guardar</UiButton>
                    </template>
                </UiCard>

                <UiCard title="Contraseña" description="Usa una contraseña larga que no uses en otro sitio.">
                    <form id="password" class="space-y-4" @submit.prevent="savePassword">
                        <UiField label="Contraseña actual" for="current_password" :error="password.errors.current_password">
                            <UiInput id="current_password" ref="currentInput" v-model="password.current_password" type="password" autocomplete="current-password" />
                        </UiField>
                        <UiField label="Contraseña nueva" for="new_password" :error="password.errors.password">
                            <UiInput id="new_password" ref="passwordInput" v-model="password.password" type="password" autocomplete="new-password" />
                        </UiField>
                        <UiField label="Repite la contraseña nueva" for="password_confirmation" :error="password.errors.password_confirmation">
                            <UiInput id="password_confirmation" v-model="password.password_confirmation" type="password" autocomplete="new-password" />
                        </UiField>
                    </form>
                    <template #footer>
                        <span v-if="password.recentlySuccessful" class="mr-auto text-xs text-success">Contraseña actualizada.</span>
                        <UiButton type="submit" form="password" variant="primary" :loading="password.processing">Cambiar contraseña</UiButton>
                    </template>
                </UiCard>

                <UiCard title="Apariencia" description="Se guarda en este navegador.">
                    <div class="grid grid-cols-3 gap-3">
                        <button
                            v-for="t in themes"
                            :key="t.value"
                            type="button"
                            :class="['flex flex-col items-center gap-2 rounded-xl border p-4 text-sm transition-colors', theme === t.value ? 'border-primary bg-primary-soft text-fg' : 'border-line text-fg-muted hover:border-line-strong']"
                            :aria-pressed="theme === t.value"
                            @click="setTheme(t.value)"
                        >
                            <component :is="t.icon" class="h-5 w-5" />{{ t.label }}
                        </button>
                    </div>
                </UiCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
