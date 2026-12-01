<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Cloud, HardDrive, Pencil, Plus, ShieldCheck, Trash2 } from 'lucide-vue-next';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiField, UiInput, UiModal, UiSelect, UiSwitch } from '@/Components/ui';

const props = defineProps({
    providers: Object,
    local: Object,
    configs: Array,
});

const active = computed(() => props.configs.find((c) => c.is_active) ?? null);

function size(bytes) {
    if (!bytes) return '0 MB';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
    return `${(bytes / 1024 ** i).toFixed(i >= 2 ? 1 : 0)} ${units[i]}`;
}

// --- Alta y edición
const editing = ref(null); // null = cerrado, {} = nueva, objeto = editar
const form = useForm({ name: '', provider: 'r2', endpoint: '', region: '', bucket: '', access_key_id: '', secret_access_key: '', public_url: '', use_path_style: false });

function open(config = null) {
    form.clearErrors();
    form.defaults({
        name: config?.name ?? '',
        provider: config?.provider ?? 'r2',
        endpoint: config?.endpoint ?? '',
        region: config?.region ?? '',
        bucket: config?.bucket ?? '',
        access_key_id: '',
        secret_access_key: '',
        public_url: config?.public_url ?? '',
        use_path_style: config?.use_path_style ?? false,
    });
    form.reset();
    editing.value = config ?? {};
}

function save() {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    editing.value?.id ? form.put(route('settings.storage.update', editing.value.id), opts) : form.post(route('settings.storage.store'), opts);
}

const busy = ref(null);
function act(name, config, confirmText = null) {
    if (confirmText && !confirm(confirmText)) return;
    busy.value = `${name}:${config?.id ?? 'local'}`;
    const done = { preserveScroll: true, onFinish: () => (busy.value = null) };
    if (name === 'destroy') return router.delete(route('settings.storage.destroy', config.id), done);
    if (name === 'local') return router.post(route('settings.storage.local'), {}, done);
    router.post(route(`settings.storage.${name}`, config.id), {}, done);
}
</script>

<template>
    <AuthenticatedLayout title="Almacenamiento">
        <PageHeader title="Almacenamiento" description="Dónde se guardan las fotos, audios, videos y documentos de los chats.">
            <UiButton variant="primary" :icon="Plus" @click="open()">Agregar conexión</UiButton>
        </PageHeader>

        <div class="mx-auto max-w-4xl space-y-4">
            <UiAlert tone="info">
                Los archivos nuevos se guardan en la conexión activa. Los que ya existen se siguen leyendo desde donde se guardaron, así que cambiar de conexión no rompe los chats anteriores.
                Por ahora los archivos del chat se siguen guardando en el disco del servidor; la conexión activa empieza a recibirlos en la próxima actualización.
            </UiAlert>

            <!-- Disco del servidor (siempre disponible, fallback) -->
            <UiCard>
                <div class="flex flex-wrap items-center gap-4">
                    <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-subtle"><HardDrive class="h-5 w-5 text-fg-muted" /></div>
                    <div class="min-w-0 flex-1">
                        <p class="flex items-center gap-2 font-medium text-fg">
                            Disco del servidor
                            <UiBadge v-if="!active" tone="success" dot>Activo</UiBadge>
                        </p>
                        <p class="text-xs text-fg-muted">{{ local.files }} archivo(s) registrados · {{ size(local.bytes) }}</p>
                    </div>
                    <UiButton v-if="active" size="sm" :loading="busy === 'local:local'" @click="act('local', null, 'Los archivos nuevos volverán al disco del servidor. ¿Continuar?')">Usar este</UiButton>
                </div>
            </UiCard>

            <UiCard v-for="c in configs" :key="c.id">
                <div class="flex flex-wrap items-start gap-4">
                    <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-subtle"><Cloud class="h-5 w-5 text-fg-muted" /></div>
                    <div class="min-w-0 flex-1 space-y-1">
                        <p class="flex flex-wrap items-center gap-2 font-medium text-fg">
                            {{ c.name }}
                            <UiBadge tone="neutral">{{ providers[c.provider] }}</UiBadge>
                            <UiBadge v-if="c.is_active" tone="success" dot>Activo</UiBadge>
                            <UiBadge v-else-if="c.read_only" tone="warning">Solo lectura</UiBadge>
                        </p>
                        <p class="truncate font-mono text-xs text-fg-muted">{{ c.bucket }}<span v-if="c.endpoint"> · {{ c.endpoint }}</span></p>
                        <p class="text-xs text-fg-muted">
                            {{ c.files }} archivo(s) · {{ size(c.bytes) }} · Llave {{ c.access_key_masked }} ·
                            {{ c.public_url ? 'Enlaces públicos' : 'Enlaces firmados (1 hora)' }}
                        </p>
                        <p v-if="c.last_error" class="text-xs text-danger">Último error: {{ c.last_error }}</p>
                        <p v-else-if="c.last_checked_at" class="flex items-center gap-1 text-xs text-fg-subtle">
                            <ShieldCheck class="h-3.5 w-3.5 text-success" /> Probada: {{ new Date(c.last_checked_at).toLocaleString() }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <UiButton size="sm" :loading="busy === `test:${c.id}`" @click="act('test', c)">Probar</UiButton>
                        <UiButton v-if="!c.is_active" size="sm" variant="primary" :loading="busy === `activate:${c.id}`"
                            @click="act('activate', c, `Los archivos nuevos se guardarán en «${c.name}». Los anteriores siguen donde están. ¿Continuar?`)">Activar</UiButton>
                        <UiButton size="sm" variant="ghost" :icon="Pencil" :aria-label="`Editar ${c.name}`" @click="open(c)" />
                        <UiButton v-if="!c.is_active" size="sm" variant="ghost" :icon="Trash2" :aria-label="`Eliminar ${c.name}`"
                            :loading="busy === `destroy:${c.id}`" @click="act('destroy', c, `¿Eliminar la conexión «${c.name}»?`)" />
                    </div>
                </div>
            </UiCard>
        </div>

        <UiModal :show="editing !== null" :title="editing?.id ? 'Editar conexión' : 'Nueva conexión'" size="md" @close="editing = null">
            <form id="storage-form" class="space-y-4" @submit.prevent="save">
                <div class="grid gap-4 sm:grid-cols-2">
                    <UiField label="Nombre" :error="form.errors.name" required><UiInput v-model="form.name" placeholder="R2 producción" /></UiField>
                    <UiField label="Proveedor" :error="form.errors.provider" required>
                        <UiSelect v-model="form.provider">
                            <option v-for="(label, key) in providers" :key="key" :value="key">{{ label }}</option>
                        </UiSelect>
                    </UiField>
                </div>
                <UiField label="Endpoint" :error="form.errors.endpoint" :required="form.provider === 'r2'"
                    :hint="form.provider === 'r2' ? 'En Cloudflare: R2 → Detalles de la cuenta → S3 API.' : 'Vacío para Amazon S3. Para otro proveedor compatible, su dirección.'">
                    <UiInput v-model="form.endpoint" class="font-mono" :placeholder="form.provider === 'r2' ? 'https://<ID de cuenta>.r2.cloudflarestorage.com' : 'https://s3.amazonaws.com'" />
                </UiField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <UiField label="Bucket" :error="form.errors.bucket" required><UiInput v-model="form.bucket" class="font-mono" placeholder="crm-archivos" /></UiField>
                    <UiField label="Región" :error="form.errors.region" :hint="form.provider === 'r2' ? 'Vacío = auto' : 'Ej.: us-east-1'">
                        <UiInput v-model="form.region" class="font-mono" :placeholder="form.provider === 'r2' ? 'auto' : 'us-east-1'" />
                    </UiField>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <UiField label="Access Key ID" :error="form.errors.access_key_id" :required="!editing?.id">
                        <UiInput v-model="form.access_key_id" class="font-mono" autocomplete="off" :placeholder="editing?.id ? `${editing.access_key_masked} (vacío = no cambiar)` : ''" />
                    </UiField>
                    <UiField label="Secret Access Key" :error="form.errors.secret_access_key" :required="!editing?.id">
                        <UiInput v-model="form.secret_access_key" type="password" class="font-mono" autocomplete="new-password" :placeholder="editing?.id ? 'guardada (vacío = no cambiar)' : ''" />
                    </UiField>
                </div>
                <UiField label="Dominio público (opcional)" :error="form.errors.public_url"
                    hint="Solo si el bucket es público, por ejemplo un dominio propio en R2. Sin él, cada enlace es firmado y vence en 1 hora.">
                    <UiInput v-model="form.public_url" class="font-mono" placeholder="https://archivos.tudominio.com" />
                </UiField>
                <UiSwitch v-model="form.use_path_style" label="Usar rutas estilo «path»" description="Solo para proveedores compatibles que lo piden (MinIO y similares)." />
                <p class="text-2xs text-fg-subtle">Las llaves se guardan cifradas. Al guardar se sube, lee y borra un archivo de prueba.</p>
            </form>
            <template #footer>
                <UiButton @click="editing = null">Cancelar</UiButton>
                <UiButton variant="primary" type="submit" form="storage-form" :loading="form.processing">Guardar y probar</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
