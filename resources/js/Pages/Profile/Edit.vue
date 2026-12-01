<script setup>
import { computed, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Copy, Fingerprint, Globe, KeyRound, LogOut, Mail, Monitor, Moon, Plus, ShieldCheck, ShieldOff, Sun, Trash2 } from 'lucide-vue-next';
import { Passkeys } from '@laravel/passkeys';
import { passkeyMessage } from '@/passkeyErrors';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiField, UiInput, UiTextarea } from '@/Components/ui';
import { useTheme } from '@/composables/useTheme';

const props = defineProps({
    devices: { type: Array, default: () => [] },
    trustDays: { type: Number, default: 0 },
    allowedIps: { type: Object, default: null },
    passkeys: { type: Array, default: () => [] },
    backupEmail: { type: Object, default: () => ({ email: null, verified: false }) },
    googleLinked: { type: Boolean, default: false },
    googleEnabled: { type: Boolean, default: false },
});

const page = usePage();
const user = page.props.auth.user;
const twoFactor = computed(() => page.props.auth.user?.two_factor);
const recoveryCodes = computed(() => page.props.flash?.recoveryCodes);
const tfa = useForm({ password: '' });
const tfaAction = ref(null); // 'codes' | 'disable'
function submitTfa() {
    const opts = { preserveScroll: true, onSuccess: () => { tfa.reset(); tfaAction.value = null; } };
    tfaAction.value === 'codes' ? tfa.post(route('two-factor.recovery-codes'), opts) : tfa.delete(route('two-factor.disable'), opts);
}
const copiedCodes = ref(false);
function copyCodes() {
    navigator.clipboard?.writeText(recoveryCodes.value.join('\n'));
    copiedCodes.value = true;
}
const { theme, setTheme } = useTheme();

// ----- Mis dispositivos
const fmt = (v) => (v ? new Date(v).toLocaleString('es-PE', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—');
const others = computed(() => props.devices.filter((d) => !d.current).length);
function revoke(device) {
    const msg = device.current ? 'Vas a cerrar la sesión en este dispositivo. ¿Continuar?' : `¿Cerrar la sesión en «${device.name}»?`;
    if (confirm(msg)) router.delete(route('profile.devices.destroy', device.id), { preserveScroll: true });
}
function revokeOthers() {
    if (confirm('¿Cerrar la sesión en todos los demás dispositivos?')) router.delete(route('profile.devices.destroy-others'), { preserveScroll: true });
}
const untrust = (device) => router.delete(route('profile.devices.untrust', device.id), { preserveScroll: true });

// ----- Llaves de acceso
const passkeySupported = Passkeys.isSupported();
const pk = useForm({ name: '', password: '' });
const pkOpen = ref(false);
const pkError = ref(null);
async function addPasskey() {
    pk.processing = true;
    pk.clearErrors();
    pkError.value = null;
    try {
        await window.axios.post(route('profile.passkeys.confirm-password'), { password: pk.password });
    } catch (e) {
        pk.setError('password', e.response?.data?.errors?.password?.[0] ?? 'No se pudo confirmar la contraseña.');
        pk.processing = false;
        return;
    }
    try {
        await Passkeys.register({ name: pk.name || 'Mi llave' });
        pk.reset();
        pkOpen.value = false;
        router.reload({ only: ['passkeys'] });
    } catch (e) {
        pkError.value = passkeyMessage(e, 'No se pudo guardar la llave de acceso.');
    } finally {
        pk.processing = false;
    }
}
const pkDelete = useForm({ password: '' });
const pkDeleting = ref(null);
const deletePasskey = () => pkDelete.delete(route('profile.passkeys.destroy', pkDeleting.value), {
    preserveScroll: true,
    onSuccess: () => { pkDelete.reset(); pkDeleting.value = null; },
});

// ----- Correo de respaldo
const backup = useForm({ backup_email: props.backupEmail.email ?? '', password: '' });
const saveBackup = () => backup.put(route('profile.backup-email'), { preserveScroll: true, onSuccess: () => backup.reset('password') });
const unlinkGoogle = () => confirm('¿Desvincular tu cuenta de Google?') && router.delete(route('profile.google.unlink'), { preserveScroll: true });

// ----- Redes permitidas (Superadministrador)
const ipsForm = useForm({ ips: (props.allowedIps?.list ?? []).join('\n'), password: '' });
function addCurrentIp() {
    const lines = ipsForm.ips.split(/[\s,]+/).filter(Boolean);
    if (!lines.includes(props.allowedIps.current)) ipsForm.ips = [...lines, props.allowedIps.current].join('\n');
}
const saveIps = () => ipsForm.put(route('profile.allowed-ips'), { preserveScroll: true, onSuccess: () => ipsForm.reset('password') });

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

                <UiCard title="Verificación en dos pasos" description="Un código del celular además de la contraseña al entrar.">
                    <template #actions>
                        <UiBadge :tone="twoFactor ? 'success' : 'neutral'" dot>{{ twoFactor ? 'Activada' : 'Desactivada' }}</UiBadge>
                    </template>
                    <UiAlert v-if="recoveryCodes" tone="warning" title="Guarda estos códigos de recuperación" class="mb-4">
                        <p class="mb-2">Cada uno sirve una vez para entrar si pierdes el celular. No se volverán a mostrar.</p>
                        <div class="grid grid-cols-2 gap-1 font-mono text-sm text-fg">
                            <span v-for="c in recoveryCodes" :key="c">{{ c }}</span>
                        </div>
                        <UiButton size="xs" class="mt-3" :icon="Copy" @click="copyCodes">{{ copiedCodes ? 'Copiados' : 'Copiar códigos' }}</UiButton>
                    </UiAlert>
                    <div v-if="!twoFactor" class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-fg-muted">Recomendado para todos. Obligatorio para tu rol si así lo definió el administrador.</p>
                        <UiButton variant="primary" :icon="ShieldCheck" :href="route('two-factor.setup')">Activar</UiButton>
                    </div>
                    <template v-else>
                        <div v-if="!tfaAction" class="flex flex-wrap gap-2">
                            <UiButton :icon="KeyRound" @click="tfaAction = 'codes'">Generar códigos nuevos</UiButton>
                            <UiButton v-if="!user.two_factor_required" variant="danger-soft" :icon="ShieldOff" @click="tfaAction = 'disable'">Desactivar</UiButton>
                        </div>
                        <form v-else class="flex flex-wrap items-end gap-2" @submit.prevent="submitTfa">
                            <UiField label="Confirma con tu contraseña" :error="tfa.errors.password" class="min-w-[220px] flex-1">
                                <UiInput v-model="tfa.password" type="password" autocomplete="current-password" autofocus />
                            </UiField>
                            <UiButton @click="tfaAction = null">Cancelar</UiButton>
                            <UiButton type="submit" :variant="tfaAction === 'disable' ? 'danger' : 'primary'" :loading="tfa.processing">{{ tfaAction === 'disable' ? 'Desactivar' : 'Generar' }}</UiButton>
                        </form>
                    </template>
                </UiCard>

                <UiCard title="Llaves de acceso" description="Entra con la huella, Face ID, Windows Hello o una llave física, sin contraseña ni código del celular.">
                    <template #actions>
                        <UiButton v-if="passkeySupported && !pkOpen" size="sm" :icon="Plus" @click="pkOpen = true">Agregar</UiButton>
                    </template>
                    <p v-if="!passkeySupported" class="text-sm text-fg-muted">Este navegador no admite llaves de acceso.</p>
                    <form v-if="pkOpen" class="mb-4 flex flex-wrap items-end gap-2" @submit.prevent="addPasskey">
                        <UiField label="Nombre" for="pk_name" class="min-w-[160px] flex-1">
                            <UiInput id="pk_name" v-model="pk.name" placeholder="Laptop de la oficina" maxlength="60" />
                        </UiField>
                        <UiField label="Tu contraseña" for="pk_password" :error="pk.errors.password" class="min-w-[160px] flex-1">
                            <UiInput id="pk_password" v-model="pk.password" type="password" autocomplete="current-password" required />
                        </UiField>
                        <UiButton @click="pkOpen = false">Cancelar</UiButton>
                        <UiButton type="submit" variant="primary" :icon="Fingerprint" :loading="pk.processing">Crear llave</UiButton>
                    </form>
                    <p v-if="pkError" class="mb-3 text-xs text-danger">{{ pkError }}</p>
                    <ul v-if="passkeys.length" class="divide-y divide-line">
                        <li v-for="p in passkeys" :key="p.id" class="flex flex-wrap items-center gap-3 py-3 first:pt-0 last:pb-0">
                            <Fingerprint class="h-4 w-4 text-fg-subtle" />
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-fg">{{ p.name }}</p>
                                <p class="text-xs text-fg-subtle">{{ p.authenticator || 'Llave de acceso' }} · Creada {{ fmt(p.created_at) }} · Último uso {{ fmt(p.last_used_at) }}</p>
                            </div>
                            <form v-if="pkDeleting === p.id" class="flex items-end gap-2" @submit.prevent="deletePasskey">
                                <UiInput v-model="pkDelete.password" type="password" placeholder="Contraseña" autocomplete="current-password" class="w-36" :error="pkDelete.errors.password" />
                                <UiButton size="xs" @click="pkDeleting = null">Cancelar</UiButton>
                                <UiButton type="submit" size="xs" variant="danger" :loading="pkDelete.processing">Eliminar</UiButton>
                            </form>
                            <UiButton v-else size="xs" variant="danger-soft" :icon="Trash2" @click="pkDeleting = p.id">Eliminar</UiButton>
                        </li>
                    </ul>
                    <p v-if="pkDelete.errors.password" class="mt-2 text-xs text-danger">{{ pkDelete.errors.password }}</p>
                    <p v-else-if="passkeySupported && !passkeys.length && !pkOpen" class="text-sm text-fg-muted">Aún no tienes llaves. Es la forma más segura de entrar.</p>
                </UiCard>

                <UiCard title="Correo de respaldo" description="Recibe los avisos de seguridad y sirve para recuperar la contraseña si pierdes el correo principal.">
                    <template #actions>
                        <UiBadge v-if="backupEmail.email" :tone="backupEmail.verified ? 'success' : 'warning'" dot>{{ backupEmail.verified ? 'Confirmado' : 'Falta confirmar' }}</UiBadge>
                    </template>
                    <form id="backup-email" class="space-y-4" @submit.prevent="saveBackup">
                        <UiField label="Correo de respaldo" for="backup_email" :error="backup.errors.backup_email" hint="Vacío para quitarlo. Te enviaremos un enlace para confirmarlo.">
                            <UiInput id="backup_email" v-model="backup.backup_email" :icon="Mail" type="email" autocomplete="email" />
                        </UiField>
                        <UiField label="Confirma con tu contraseña" for="backup_password" :error="backup.errors.password">
                            <UiInput id="backup_password" v-model="backup.password" type="password" autocomplete="current-password" />
                        </UiField>
                    </form>
                    <div v-if="googleEnabled" class="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-line pt-4 text-sm">
                        <span class="text-fg-muted">{{ googleLinked ? 'Tu cuenta de Google está vinculada para entrar.' : 'Puedes entrar con la cuenta de Google de tu mismo correo.' }}</span>
                        <UiButton v-if="googleLinked" size="xs" @click="unlinkGoogle">Desvincular Google</UiButton>
                    </div>
                    <template #footer>
                        <UiButton type="submit" form="backup-email" variant="primary" :loading="backup.processing">Guardar</UiButton>
                    </template>
                </UiCard>

                <UiCard id="dispositivos" title="Mis dispositivos" description="Dónde está abierta tu cuenta. Te avisamos por correo cuando se entra desde uno nuevo.">
                    <template #actions>
                        <UiButton v-if="others" size="sm" variant="danger-soft" :icon="LogOut" @click="revokeOthers">Cerrar en los demás</UiButton>
                    </template>
                    <ul class="divide-y divide-line">
                        <li v-for="d in devices" :key="d.id" class="flex flex-wrap items-center gap-3 py-3 first:pt-0 last:pb-0">
                            <div class="min-w-0 flex-1">
                                <p class="flex flex-wrap items-center gap-2 text-sm font-medium text-fg">
                                    {{ d.name }}
                                    <UiBadge v-if="d.current" tone="primary">Este dispositivo</UiBadge>
                                    <UiBadge v-if="d.trusted_until" tone="success" dot>De confianza</UiBadge>
                                </p>
                                <p class="text-xs text-fg-subtle">
                                    IP {{ d.ip || '—' }} · Último uso {{ fmt(d.last_used_at) }}
                                    <template v-if="d.trusted_until"> · Sin código hasta {{ fmt(d.trusted_until) }}</template>
                                </p>
                            </div>
                            <div class="flex gap-2">
                                <UiButton v-if="d.trusted_until" size="xs" @click="untrust(d)">Pedir código</UiButton>
                                <UiButton size="xs" variant="danger-soft" @click="revoke(d)">Cerrar sesión</UiButton>
                            </div>
                        </li>
                    </ul>
                    <p v-if="twoFactor && trustDays" class="mt-4 text-xs text-fg-subtle">Al ingresar el código del celular puedes marcar el dispositivo como de confianza: no lo volverá a pedir durante {{ trustDays }} días.</p>
                </UiCard>

                <UiCard v-if="allowedIps" title="Redes permitidas" description="Solo para el Superadministrador: limita desde qué IP o VPN se puede entrar con tu rol.">
                    <template #actions>
                        <UiBadge :tone="allowedIps.list.length ? 'success' : 'neutral'" dot>{{ allowedIps.list.length ? 'Restringido' : 'Cualquier red' }}</UiBadge>
                    </template>
                    <form id="allowed-ips" class="space-y-4" @submit.prevent="saveIps">
                        <UiField label="IP o rangos, uno por línea" for="ips" :error="ipsForm.errors.ips" :hint="`Tu IP actual es ${allowedIps.current}. Vacío = sin restricción.`">
                            <UiTextarea id="ips" v-model="ipsForm.ips" rows="4" class="font-mono" placeholder="190.12.34.56&#10;10.8.0.0/24" />
                        </UiField>
                        <UiButton size="xs" :icon="Globe" @click="addCurrentIp">Agregar mi IP actual</UiButton>
                        <UiField label="Confirma con tu contraseña" for="ips_password" :error="ipsForm.errors.password">
                            <UiInput id="ips_password" v-model="ipsForm.password" type="password" autocomplete="current-password" />
                        </UiField>
                        <UiAlert tone="info">Si quedas fuera (cambió la IP de la oficina), en el servidor corre <code class="font-mono">php artisan security:superadmin-ips --clear</code>.</UiAlert>
                    </form>
                    <template #footer>
                        <UiButton type="submit" form="allowed-ips" variant="primary" :loading="ipsForm.processing">Guardar</UiButton>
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
