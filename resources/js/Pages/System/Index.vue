<script setup>
import { computed } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle, Archive, Bug, CheckCircle2, CheckCheck, DatabaseBackup, FlaskConical, HelpCircle, RefreshCw, ShieldCheck, Trash2, XCircle,
} from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiSelect, UiTable } from '@/Components/ui';

const props = defineProps({
    checks: Object,
    stats: Object,
    backups: Array,
    errors: Array,
    retention: Object,
});

const style = {
    ok: { icon: CheckCircle2, color: 'text-success', tone: 'success', label: 'Bien' },
    warn: { icon: AlertTriangle, color: 'text-warning', tone: 'warning', label: 'Revisar' },
    fail: { icon: XCircle, color: 'text-danger', tone: 'danger', label: 'Falla' },
};
const styleOf = (s) => style[s] || { icon: HelpCircle, color: 'text-fg-subtle', tone: 'neutral', label: '—' };
const fails = computed(() => Object.values(props.checks).filter((c) => c.status === 'fail').length);
const warns = computed(() => Object.values(props.checks).filter((c) => c.status === 'warn').length);

const size = (b) => (b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const post = (name, param) => router.post(route(name, param), {}, { preserveScroll: true });
const refresh = () => router.reload({ preserveScroll: true });

const form = useForm({ ...props.retention });
const messageOptions = [
    { value: 0, label: 'Conservar siempre' }, { value: 90, label: '3 meses' }, { value: 180, label: '6 meses' },
    { value: 365, label: '1 año' }, { value: 730, label: '2 años' }, { value: 1095, label: '3 años' },
];
const mediaOptions = [
    { value: 0, label: 'Conservar siempre' }, { value: 30, label: '1 mes' }, { value: 90, label: '3 meses' },
    { value: 180, label: '6 meses' }, { value: 365, label: '1 año' },
];
const contactOptions = [
    { value: 0, label: 'Nunca' }, { value: 365, label: 'Tras 1 año sin actividad' },
    { value: 730, label: 'Tras 2 años sin actividad' }, { value: 1095, label: 'Tras 3 años sin actividad' },
];
function saveRetention() {
    const destructive = form.retention_messages_days || form.retention_media_days || form.retention_closed_contacts_days;
    if (destructive && !confirm('Lo que pase de estos plazos se borrará para siempre cada noche. ¿Continuar?')) return;
    form.put(route('system.retention.update'), { preserveScroll: true });
}
</script>

<template>
    <AuthenticatedLayout title="Sistema">
        <PageHeader title="Sistema" description="Estado de la instalación, copias de seguridad, errores y conservación de datos.">
            <UiBadge :tone="fails ? 'danger' : warns ? 'warning' : 'success'" dot>{{ fails ? `${fails} por corregir` : warns ? `${warns} por revisar` : 'Todo en orden' }}</UiBadge>
            <UiButton :icon="RefreshCw" @click="refresh">Actualizar</UiButton>
        </PageHeader>

        <div class="space-y-4">
            <UiCard title="Revisión de la instalación" description="Lo mismo que muestra php artisan system:check en el servidor.">
                <div class="grid gap-2 md:grid-cols-2 xl:grid-cols-3">
                    <div v-for="(c, key) in checks" :key="key" class="flex items-start gap-3 rounded-lg border border-line p-3">
                        <component :is="styleOf(c.status).icon" :class="['mt-0.5 h-4 w-4 shrink-0', styleOf(c.status).color]" />
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-fg">{{ c.label }}</p>
                            <p class="text-xs text-fg-muted">{{ c.message }}</p>
                        </div>
                    </div>
                </div>
            </UiCard>

            <UiCard :padded="false">
                <template #header>
                    <div class="flex w-full flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="font-semibold text-fg">Copias de seguridad</h3>
                            <p class="text-xs text-fg-subtle">Cada día a las 3:00 en «{{ stats.backup_disk }}», se guardan {{ stats.backup_keep_days }} días. Prueba de restauración el día 1 de cada mes{{ stats.verify_database ? '' : ' (solo revisa el archivo: falta BACKUP_VERIFY_DATABASE)' }}.</p>
                        </div>
                        <UiButton variant="primary" :icon="DatabaseBackup" @click="post('system.backups.run')">Hacer copia ahora</UiButton>
                    </div>
                </template>
                <UiEmpty v-if="!backups.length" :icon="Archive" title="Todavía no hay copias" description="La primera se hará esta noche, o hazla ahora con el botón." compact />
                <UiTable v-else min-width="720px">
                    <thead>
                        <tr><th>Fecha</th><th>Resultado</th><th class="text-right">Tamaño</th><th>Prueba</th><th class="w-24"></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="b in backups" :key="b.id" :class="b.pruned && 'opacity-50'">
                            <td class="whitespace-nowrap">
                                <p class="text-fg">{{ b.created_at }}</p>
                                <p class="text-xs text-fg-subtle">{{ b.trigger === 'manual' ? 'Manual' : 'Programada' }} · {{ Math.round(b.duration_ms / 1000) }} s</p>
                            </td>
                            <td>
                                <UiBadge v-if="b.status === 'ok' && !b.pruned" tone="success" size="xs" :icon="CheckCircle2">Completa</UiBadge>
                                <UiBadge v-else-if="b.pruned" size="xs">Borrada por antigüedad</UiBadge>
                                <span v-else class="flex items-start gap-1.5 text-xs text-danger"><XCircle class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ b.error }}</span>
                            </td>
                            <td class="text-right tabular-nums">{{ b.status === 'ok' ? size(b.size) : '—' }}</td>
                            <td>
                                <span v-if="b.verify_result" :class="['flex items-start gap-1.5 text-xs', b.verify_result === 'ok' ? 'text-success' : 'text-danger']">
                                    <component :is="b.verify_result === 'ok' ? ShieldCheck : XCircle" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                    <span>{{ b.verify_message }} <span class="text-fg-subtle">({{ b.verified_at }})</span></span>
                                </span>
                                <span v-else class="text-xs text-fg-subtle">Sin probar</span>
                            </td>
                            <td class="text-right">
                                <UiButton v-if="b.status === 'ok' && !b.pruned" size="xs" variant="ghost" :icon="FlaskConical" @click="post('system.backups.verify', b.id)">Probar</UiButton>
                            </td>
                        </tr>
                    </tbody>
                </UiTable>
            </UiCard>

            <UiCard :padded="false">
                <template #header>
                    <div class="flex w-full flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="font-semibold text-fg">Errores</h3>
                            <p class="text-xs text-fg-subtle">Agrupados por tipo y lugar. Te avisamos la primera vez y, si se repite, una vez por hora.</p>
                        </div>
                        <UiButton v-if="errors.length" size="sm" :icon="CheckCheck" @click="post('system.errors.resolve-all')">Marcar todos como revisados</UiButton>
                    </div>
                </template>
                <UiEmpty v-if="!errors.length" :icon="Bug" title="Sin errores pendientes" compact />
                <ul v-else class="divide-y divide-line">
                    <li v-for="e in errors" :key="e.id" class="flex items-start gap-3 px-4 py-3">
                        <UiBadge :tone="e.count > 10 ? 'danger' : 'warning'" size="xs">{{ e.count }}×</UiBadge>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-fg">{{ e.exception }}</p>
                            <p class="break-words text-sm text-fg-muted">{{ e.message }}</p>
                            <p class="mt-1 truncate font-mono text-2xs text-fg-subtle">{{ e.location }} · {{ e.url }}</p>
                            <p class="text-2xs text-fg-subtle">Primera vez {{ e.first_seen_at }} · última {{ e.last_seen_at }}</p>
                        </div>
                        <UiButton size="xs" variant="ghost" icon-only :icon="CheckCheck" aria-label="Marcar como revisado" @click="post('system.errors.resolve', e.id)" />
                    </li>
                </ul>
            </UiCard>

            <UiCard title="Conservación de datos" description="Cuánto tiempo se guardan los datos de los clientes (Ley 29733). Se aplica cada noche a las 3:30.">
                <form id="retention" class="grid gap-4 md:grid-cols-3" @submit.prevent="saveRetention">
                    <UiField label="Mensajes de los chats" hint="Los pedidos y sus montos no se borran." :error="form.errors.retention_messages_days">
                        <UiSelect v-model="form.retention_messages_days" :options="messageOptions" />
                    </UiField>
                    <UiField label="Fotos, audios y documentos" hint="Pesan más; puedes borrarlos antes que el texto." :error="form.errors.retention_media_days">
                        <UiSelect v-model="form.retention_media_days" :options="mediaOptions" />
                    </UiField>
                    <UiField label="Anonimizar clientes inactivos" hint="Quita nombre, teléfono y dirección; nunca con pedidos abiertos." :error="form.errors.retention_closed_contacts_days">
                        <UiSelect v-model="form.retention_closed_contacts_days" :options="contactOptions" />
                    </UiField>
                </form>
                <UiAlert tone="info" class="mt-4">
                    Los avisos crudos que envía WhatsApp se borran siempre a los 30 días. Para un pedido de borrado puntual, usa «Borrar datos personales» en la ficha del cliente dentro del chat.
                </UiAlert>
                <template #footer>
                    <span class="mr-auto text-xs text-fg-subtle">
                        <template v-if="retention.last_pruned_at">Última limpieza: {{ retention.last_pruned_at }} · {{ retention.last_prune_stats?.messages ?? 0 }} mensajes, {{ retention.last_prune_stats?.media_files ?? 0 }} archivos, {{ retention.last_prune_stats?.contacts ?? 0 }} clientes.</template>
                        <template v-else>Aún no se ha ejecutado.</template>
                    </span>
                    <UiButton type="submit" form="retention" variant="primary" :icon="Trash2" :loading="form.processing">Guardar plazos</UiButton>
                </template>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
