<script setup>
import axios from 'axios';
import { computed, reactive, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle, BookOpen, CheckCircle2, Cloud, Copy, Eye, FlaskConical, Globe, History, KeyRound, Pencil, Plus,
    RefreshCw, Trash2, Webhook,
    FileJson,
} from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import {
    PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSelect, UiSwitch, UiTable,
    UiTabs, UiTextarea,
} from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    sources: Array,
    syncs: Array,
    infoSources: Array,
    fields: Object,
    allowPrivate: Boolean,
});

const tab = ref('catalog');
const tabs = computed(() => [
    { value: 'catalog', label: 'Catálogo externo', icon: Cloud, count: props.sources.length },
    { value: 'info', label: 'Fuentes de información', icon: BookOpen, count: props.infoSources.length },
]);

const authTypes = [
    { value: 'none', label: 'Sin autenticación' },
    { value: 'bearer', label: 'Token (Bearer)' },
    { value: 'header', label: 'Cabecera propia' },
];
const intervals = [
    { value: 0, label: 'Solo manual o por webhook' },
    { value: 15, label: 'Cada 15 minutos' },
    { value: 30, label: 'Cada 30 minutos' },
    { value: 60, label: 'Cada hora' },
    { value: 180, label: 'Cada 3 horas' },
    { value: 360, label: 'Cada 6 horas' },
    { value: 720, label: 'Cada 12 horas' },
    { value: 1440, label: 'Una vez al día' },
];
const intervalLabel = (m) => intervals.find((i) => i.value === m)?.label ?? `Cada ${m} min`;
const triggers = { manual: 'Manual', schedule: 'Programada', webhook: 'Webhook' };

function sourceStatus(s) {
    if (!s.is_active) return { tone: 'neutral', label: 'Pausado' };
    if (s.consecutive_failures) return { tone: 'danger', label: 'Con errores' };
    if (!s.last_success_at) return { tone: 'warning', label: 'Sin sincronizar' };
    return { tone: 'success', label: 'Al día' };
}

// --- Catálogo: formulario -------------------------------------------------
const defaultMap = () => Object.fromEntries(Object.entries(props.fields).map(([k, f]) => [k, f.default]));
const sourceForm = useForm({
    name: '', url: '', auth_type: 'none', auth_header: '', auth_secret: '', items_path: 'data',
    field_map: defaultMap(), sync_minutes: 60, is_active: true,
});
const editingSource = ref(null);
const showSourceModal = ref(false);

function openSource(source = null) {
    editingSource.value = source;
    sourceForm.clearErrors();
    if (source) {
        Object.assign(sourceForm, {
            name: source.name, url: source.url, auth_type: source.auth_type, auth_header: source.auth_header || '',
            auth_secret: '', items_path: source.items_path || '', field_map: { ...defaultMap(), ...source.field_map },
            sync_minutes: source.sync_minutes, is_active: source.is_active,
        });
    } else {
        sourceForm.reset();
        sourceForm.field_map = defaultMap();
    }
    showSourceModal.value = true;
}

function saveSource() {
    const opts = { preserveScroll: true, onSuccess: () => (showSourceModal.value = false) };
    editingSource.value
        ? sourceForm.put(route('catalog.sources.update', editingSource.value.id), opts)
        : sourceForm.post(route('catalog.sources.store'), opts);
}

function destroySource(source) {
    if (confirm(`¿Eliminar la conexión «${source.name}»? Sus ${source.products_count} productos quedarán inactivos.`)) {
        router.delete(route('catalog.sources.destroy', source.id), { preserveScroll: true });
    }
}

const busy = ref(null);
function syncNow(source) {
    router.post(route('catalog.sources.sync', source.id), {}, {
        preserveScroll: true,
        onStart: () => (busy.value = `sync-${source.id}`),
        onFinish: () => (busy.value = null),
    });
}

// --- Catálogo: vista previa -----------------------------------------------
const preview = ref(null); // { source, loading, result, error }
async function test(source) {
    preview.value = { source, loading: true, result: null, error: null };
    try {
        const { data } = await axios.post(route('catalog.sources.test', source.id));
        preview.value.result = data;
    } catch (e) {
        preview.value.error = e.response?.data?.message || 'No se pudo conectar con el endpoint.';
    } finally {
        preview.value.loading = false;
    }
}

// --- Catálogo: webhook ----------------------------------------------------
const secrets = reactive({});
const copied = ref(null);
function copy(text, key) {
    navigator.clipboard?.writeText(text);
    copied.value = key;
    setTimeout(() => (copied.value = null), 2000);
}
async function reveal(source) {
    const { data } = await axios.post(route('catalog.sources.reveal-webhook', source.id));
    secrets[source.id] = data.secret;
}
function rotate(source) {
    if (confirm('El secreto actual dejará de funcionar y tendrás que actualizarlo en el otro sistema. ¿Continuar?')) {
        delete secrets[source.id];
        router.post(route('catalog.sources.rotate-webhook', source.id), {}, { preserveScroll: true });
    }
}

// --- Fuentes de información -----------------------------------------------
const infoForm = useForm({
    name: '', description: '', url: '', auth_type: 'none', auth_header: '', auth_secret: '',
    needs_query: false, cache_minutes: 10, max_chars: 3000, is_active: true,
});
const editingInfo = ref(null);
const showInfoModal = ref(false);

function openInfo(source = null) {
    editingInfo.value = source;
    infoForm.clearErrors();
    if (source) {
        Object.assign(infoForm, {
            name: source.name, description: source.description, url: source.url, auth_type: source.auth_type,
            auth_header: source.auth_header || '', auth_secret: '', needs_query: source.needs_query,
            cache_minutes: source.cache_minutes, max_chars: source.max_chars, is_active: source.is_active,
        });
    } else {
        infoForm.reset();
    }
    showInfoModal.value = true;
}

function saveInfo() {
    const opts = { preserveScroll: true, onSuccess: () => (showInfoModal.value = false) };
    editingInfo.value
        ? infoForm.put(route('catalog.info.update', editingInfo.value.id), opts)
        : infoForm.post(route('catalog.info.store'), opts);
}

function destroyInfo(source) {
    if (confirm(`¿Eliminar la fuente «${source.name}»? La IA dejará de consultarla.`)) {
        router.delete(route('catalog.info.destroy', source.id), { preserveScroll: true });
    }
}

const infoTest = ref(null); // { source, query, loading, content, error }
function openInfoTest(source) {
    infoTest.value = { source, query: '', loading: false, content: null, error: null };
    if (!source.needs_query) runInfoTest();
}
async function runInfoTest() {
    const t = infoTest.value;
    t.loading = true;
    t.error = null;
    t.content = null;
    try {
        const { data } = await axios.post(route('catalog.info.test', t.source.id), { consulta: t.query });
        t.content = typeof data.content === 'string' ? data.content : JSON.stringify(data.content, null, 2);
    } catch (e) {
        t.error = e.response?.data?.message || 'No se pudo consultar la fuente.';
    } finally {
        t.loading = false;
    }
}
</script>

<template>
    <AuthenticatedLayout title="Catálogo externo">
        <PageHeader title="Catálogo externo y fuentes" description="Productos que llegan de tu otro sistema y páginas que la IA puede consultar cuando el cliente pregunta.">
            <UiButton v-if="tab === 'catalog'" variant="primary" :icon="Plus" @click="openSource()">Conectar catálogo</UiButton>
            <UiButton v-else variant="primary" :icon="Plus" @click="openInfo()">Nueva fuente</UiButton>
            <UiButton :href="route('integrations.docs', 'catalogo')" :icon="FileJson">Formato de datos (JSON)</UiButton>
        </PageHeader>

        <UiTabs v-model="tab" :options="tabs" variant="underline" class="mb-4" />

        <!-- ================= Catálogo externo ================= -->
        <div v-if="tab === 'catalog'" class="space-y-4">
            <UiAlert v-if="allowPrivate" tone="warning" title="Direcciones internas permitidas">
                Este servidor acepta catálogos en la red interna (CATALOG_ALLOW_PRIVATE_HOSTS). Úsalo solo si el otro sistema está en tu misma red.
            </UiAlert>

            <UiCard v-if="!sources.length">
                <UiEmpty :icon="Cloud" title="Aún no hay un catálogo conectado" description="Conecta el endpoint de tu otro sistema y los productos aparecerán aquí y en la IA, con su precio y stock.">
                    <UiButton variant="primary" :icon="Plus" @click="openSource()">Conectar catálogo</UiButton>
                </UiEmpty>
            </UiCard>

            <UiCard v-for="source in sources" :key="source.id" :padded="false">
                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-line px-4 py-3">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="font-semibold text-fg">{{ source.name }}</h3>
                            <UiBadge :tone="sourceStatus(source).tone" size="xs" dot>{{ sourceStatus(source).label }}</UiBadge>
                        </div>
                        <p class="mt-0.5 truncate font-mono text-xs text-fg-subtle">{{ source.url }}</p>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <UiButton size="sm" variant="ghost" :icon="FlaskConical" @click="test(source)">Probar</UiButton>
                        <UiButton size="sm" :icon="RefreshCw" :loading="busy === `sync-${source.id}`" @click="syncNow(source)">Sincronizar ahora</UiButton>
                        <UiButton size="sm" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openSource(source)" />
                        <UiButton size="sm" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="destroySource(source)" />
                    </div>
                </div>

                <dl class="grid grid-cols-2 gap-px bg-line sm:grid-cols-4">
                    <div class="bg-surface px-4 py-3">
                        <dt class="text-xs text-fg-subtle">Productos activos</dt>
                        <dd class="text-lg font-semibold tabular-nums text-fg">{{ source.active_products_count }} <span class="text-xs font-normal text-fg-subtle">de {{ source.products_count }}</span></dd>
                    </div>
                    <div class="bg-surface px-4 py-3">
                        <dt class="text-xs text-fg-subtle">Última sincronización buena</dt>
                        <dd class="text-sm font-medium text-fg">{{ source.last_success_at || '—' }}</dd>
                    </div>
                    <div class="bg-surface px-4 py-3">
                        <dt class="text-xs text-fg-subtle">Frecuencia</dt>
                        <dd class="text-sm font-medium text-fg">{{ intervalLabel(source.sync_minutes) }}</dd>
                    </div>
                    <div class="bg-surface px-4 py-3">
                        <dt class="text-xs text-fg-subtle">Autenticación</dt>
                        <dd class="text-sm font-medium text-fg">{{ authTypes.find((a) => a.value === source.auth_type)?.label }}</dd>
                    </div>
                </dl>

                <div v-if="source.last_error" class="border-t border-line px-4 py-3">
                    <UiAlert tone="danger" :title="source.consecutive_failures === 1 ? 'Falló la última sincronización' : `Falló ${source.consecutive_failures} veces seguidas`">
                        {{ source.last_error }} La IA sigue usando el último catálogo bueno.
                    </UiAlert>
                </div>

                <details class="group border-t border-line">
                    <summary class="flex cursor-pointer list-none items-center gap-2 px-4 py-3 text-sm font-medium text-fg hover:bg-subtle">
                        <Webhook class="h-4 w-4 text-fg-subtle" /> Aviso de cambios (webhook)
                        <span class="ml-auto text-xs font-normal text-fg-subtle group-open:hidden">Mostrar</span>
                    </summary>
                    <div class="space-y-3 px-4 pb-4 text-sm">
                        <p class="text-fg-muted">El otro sistema puede avisar aquí cuando cambie un precio o el stock, firmando cada aviso con el secreto. Ver el <Link :href="route('integrations.docs', 'catalogo')" class="ui-link">formato de datos</Link>.</p>
                        <UiField label="URL">
                            <div class="flex gap-2">
                                <UiInput :model-value="source.webhook_url" readonly class="flex-1 font-mono" />
                                <UiButton :icon="Copy" @click="copy(source.webhook_url, `url-${source.id}`)">{{ copied === `url-${source.id}` ? 'Copiado' : 'Copiar' }}</UiButton>
                            </div>
                        </UiField>
                        <UiField label="Secreto para firmar">
                            <div class="flex gap-2">
                                <UiInput :model-value="secrets[source.id] || '••••••••••••••••••••••••'" readonly class="flex-1 font-mono" />
                                <UiButton v-if="!secrets[source.id]" :icon="Eye" @click="reveal(source)">Mostrar</UiButton>
                                <UiButton v-else :icon="Copy" @click="copy(secrets[source.id], `secret-${source.id}`)">{{ copied === `secret-${source.id}` ? 'Copiado' : 'Copiar' }}</UiButton>
                            </div>
                        </UiField>
                        <div class="flex justify-end">
                            <UiButton size="xs" variant="danger-soft" :icon="KeyRound" @click="rotate(source)">Generar secreto nuevo</UiButton>
                        </div>
                    </div>
                </details>
            </UiCard>

            <UiCard v-if="syncs.length" title="Historial de sincronizaciones" flush>
                <template #actions><History class="h-4 w-4 text-fg-subtle" /></template>
                <UiTable min-width="640px">
                    <thead>
                        <tr><th>Fecha</th><th>Catálogo</th><th>Origen</th><th>Resultado</th><th class="text-right">Recibidos</th><th class="text-right">Nuevos</th><th class="text-right">Actualizados</th><th class="text-right">Desactivados</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in syncs" :key="s.id">
                            <td class="whitespace-nowrap text-fg-subtle">{{ s.created_at }}</td>
                            <td class="text-fg">{{ s.source || '—' }}</td>
                            <td>{{ triggers[s.trigger] || s.trigger }}</td>
                            <td>
                                <UiBadge v-if="s.status === 'ok'" tone="success" size="xs" :icon="CheckCircle2">Correcta</UiBadge>
                                <span v-else class="flex items-start gap-1.5 text-xs text-danger"><AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ s.error }}</span>
                            </td>
                            <td class="text-right tabular-nums">{{ s.received }}</td>
                            <td class="text-right tabular-nums">{{ s.created }}</td>
                            <td class="text-right tabular-nums">{{ s.updated }}</td>
                            <td class="text-right tabular-nums">{{ s.deactivated }}</td>
                        </tr>
                    </tbody>
                </UiTable>
            </UiCard>
        </div>

        <!-- ================= Fuentes de información ================= -->
        <div v-else class="space-y-4">
            <UiAlert tone="info">
                La IA consulta estas direcciones solo cuando el cliente pregunta algo que no sabe (horarios, estado de un pedido, preguntas frecuentes). Las respuestas se guardan en caché y hay un límite de consultas por conversación.
            </UiAlert>

            <UiCard v-if="!infoSources.length">
                <UiEmpty :icon="Globe" title="Sin fuentes de información" description="Agrega una URL que devuelva JSON o texto, por ejemplo el estado de un pedido en tu otro sistema.">
                    <UiButton variant="primary" :icon="Plus" @click="openInfo()">Nueva fuente</UiButton>
                </UiEmpty>
            </UiCard>

            <div v-else class="grid gap-3 md:grid-cols-2">
                <UiCard v-for="source in infoSources" :key="source.id" :class="!source.is_active && 'opacity-60'">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="flex flex-wrap items-center gap-2 font-semibold text-fg">
                                <code class="font-mono text-sm">{{ source.name }}</code>
                                <UiBadge v-if="!source.is_active" size="xs">Pausada</UiBadge>
                                <UiBadge v-else-if="source.last_error" tone="danger" size="xs" dot>Error</UiBadge>
                                <UiBadge v-else tone="success" size="xs" dot>Activa</UiBadge>
                            </p>
                            <p class="mt-1 text-sm text-fg-muted">{{ source.description }}</p>
                        </div>
                        <div class="flex shrink-0 gap-1">
                            <UiButton size="xs" variant="ghost" icon-only :icon="FlaskConical" aria-label="Probar" @click="openInfoTest(source)" />
                            <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openInfo(source)" />
                            <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="destroyInfo(source)" />
                        </div>
                    </div>
                    <p class="mt-3 truncate font-mono text-xs text-fg-subtle">{{ source.url }}</p>
                    <div class="mt-2 flex flex-wrap gap-1.5">
                        <UiBadge size="xs">Caché {{ source.cache_minutes ? `${source.cache_minutes} min` : 'desactivada' }}</UiBadge>
                        <UiBadge size="xs">Máx. {{ source.max_chars }} caracteres</UiBadge>
                        <UiBadge v-if="source.needs_query" tone="info" size="xs">Pide un dato al cliente</UiBadge>
                    </div>
                    <p v-if="source.last_error" class="mt-2 text-xs text-danger">{{ source.last_error }}</p>
                    <p v-else-if="source.last_used_at" class="mt-2 text-xs text-fg-subtle">Última consulta: {{ source.last_used_at }}</p>
                </UiCard>
            </div>
        </div>

        <!-- ================= Modal: catálogo ================= -->
        <UiModal :show="showSourceModal" :title="editingSource ? 'Editar catálogo' : 'Conectar catálogo'" size="lg" @close="showSourceModal = false">
            <form id="source-form" class="space-y-5" @submit.prevent="saveSource">
                <div class="grid gap-4 sm:grid-cols-2">
                    <UiField label="Nombre" :error="sourceForm.errors.name" required>
                        <UiInput v-model="sourceForm.name" placeholder="Ej.: Inventario de la tienda" />
                    </UiField>
                    <UiField label="Sincronizar" :error="sourceForm.errors.sync_minutes">
                        <UiSelect v-model="sourceForm.sync_minutes" :options="intervals" />
                    </UiField>
                </div>
                <UiField label="URL del endpoint" hint="Debe devolver JSON. Si pagina, sigue “next”, “next_page_url” o “links.next”." :error="sourceForm.errors.url" required>
                    <UiInput v-model="sourceForm.url" class="font-mono" placeholder="https://mi-sistema.pe/api/catalogo" />
                </UiField>

                <div class="grid gap-4 sm:grid-cols-3">
                    <UiField label="Autenticación" :error="sourceForm.errors.auth_type">
                        <UiSelect v-model="sourceForm.auth_type" :options="authTypes" />
                    </UiField>
                    <UiField v-if="sourceForm.auth_type === 'header'" label="Nombre de la cabecera" :error="sourceForm.errors.auth_header">
                        <UiInput v-model="sourceForm.auth_header" class="font-mono" placeholder="X-Api-Key" />
                    </UiField>
                    <UiField v-if="sourceForm.auth_type !== 'none'" :label="sourceForm.auth_type === 'bearer' ? 'Token' : 'Valor'" :error="sourceForm.errors.auth_secret" :class="sourceForm.auth_type === 'bearer' && 'sm:col-span-2'">
                        <UiInput v-model="sourceForm.auth_secret" type="password" autocomplete="new-password" class="font-mono" :placeholder="editingSource?.has_secret ? 'guardado (vacío = no cambiar)' : ''" />
                    </UiField>
                </div>

                <fieldset class="space-y-3 rounded-lg border border-line p-4">
                    <legend class="px-1 text-sm font-semibold text-fg">Mapeo de campos</legend>
                    <UiField label="Ruta de la lista de productos" hint="Dónde está la lista dentro del JSON. Vacío si la respuesta ya es una lista. Ej.: data o result.items" :error="sourceForm.errors.items_path">
                        <UiInput v-model="sourceForm.items_path" class="font-mono" placeholder="data" />
                    </UiField>
                    <p class="text-xs text-fg-subtle">Escribe el nombre del campo en tu JSON para cada dato. Admite rutas con punto (ej.: precios.venta).</p>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <UiField v-for="(field, key) in fields" :key="key" :label="field.label" :required="field.required" :error="sourceForm.errors[`field_map.${key}`]">
                            <UiInput v-model="sourceForm.field_map[key]" size="sm" class="font-mono" :placeholder="field.required ? field.default : 'no usar'" />
                        </UiField>
                    </div>
                </fieldset>

                <UiSwitch v-model="sourceForm.is_active" label="Conexión activa" description="Si la pausas, los productos se quedan como están y no se sincroniza." />
            </form>
            <template #footer>
                <UiButton @click="showSourceModal = false">Cancelar</UiButton>
                <UiButton type="submit" form="source-form" variant="primary" :loading="sourceForm.processing">Guardar</UiButton>
            </template>
        </UiModal>

        <!-- ================= Modal: vista previa ================= -->
        <UiModal :show="!!preview" :title="preview ? `Prueba de ${preview.source.name}` : ''" description="Primera página del endpoint, sin guardar nada." size="xl" @close="preview = null">
            <template v-if="preview">
                <p v-if="preview.loading" class="py-8 text-center text-sm text-fg-subtle">Consultando el endpoint…</p>
                <UiAlert v-else-if="preview.error" tone="danger" title="No funcionó">{{ preview.error }}</UiAlert>
                <div v-else-if="preview.result" class="space-y-4">
                    <div class="flex flex-wrap gap-2">
                        <UiBadge tone="info">{{ preview.result.received }} recibidos</UiBadge>
                        <UiBadge tone="success" :icon="CheckCircle2">{{ preview.result.valid }} válidos</UiBadge>
                        <UiBadge v-if="preview.result.skipped" tone="warning" :icon="AlertTriangle">{{ preview.result.skipped }} con errores</UiBadge>
                    </div>
                    <UiAlert v-if="preview.result.errors?.length" tone="warning" title="Productos que se saltarán">
                        <p v-for="(e, i) in preview.result.errors" :key="i" class="text-xs">{{ e }}</p>
                    </UiAlert>
                    <UiTable v-if="preview.result.items?.length" min-width="560px">
                        <thead><tr><th>ID</th><th>Nombre</th><th>Categoría</th><th class="text-right">Precio</th><th class="text-right">Stock</th></tr></thead>
                        <tbody>
                            <tr v-for="item in preview.result.items" :key="item.external_id">
                                <td class="font-mono text-xs">{{ item.external_id }}</td>
                                <td class="text-fg">{{ item.nombre }}</td>
                                <td class="text-fg-muted">{{ item.categoria || '—' }}</td>
                                <td class="text-right tabular-nums">{{ money(item.precio) }}</td>
                                <td class="text-right tabular-nums">{{ item.stock ?? 'Sin control' }}</td>
                            </tr>
                        </tbody>
                    </UiTable>
                    <details v-if="preview.result.sample_raw" class="rounded-lg border border-line">
                        <summary class="cursor-pointer px-3 py-2 text-sm text-fg-muted">Ver el primer producto tal como llegó</summary>
                        <pre class="max-h-64 overflow-auto border-t border-line bg-subtle p-3 text-xs">{{ JSON.stringify(preview.result.sample_raw, null, 2) }}</pre>
                    </details>
                </div>
            </template>
            <template #footer>
                <UiButton @click="preview = null">Cerrar</UiButton>
                <UiButton v-if="preview?.result?.valid" variant="primary" :icon="RefreshCw" @click="syncNow(preview.source); preview = null">Sincronizar ahora</UiButton>
            </template>
        </UiModal>

        <!-- ================= Modal: fuente de información ================= -->
        <UiModal :show="showInfoModal" :title="editingInfo ? 'Editar fuente' : 'Nueva fuente de información'" size="lg" @close="showInfoModal = false">
            <form id="info-form" class="space-y-4" @submit.prevent="saveInfo">
                <UiField label="Identificador" hint="Minúsculas y guiones bajos. La IA la verá con este nombre." :error="infoForm.errors.name" required>
                    <UiInput v-model="infoForm.name" class="font-mono" placeholder="estado_pedido" />
                </UiField>
                <UiField label="¿Cuándo debe usarla la IA?" hint="Descríbelo como se lo dirías a un asesor nuevo." :error="infoForm.errors.description" required>
                    <UiTextarea v-model="infoForm.description" rows="2" placeholder="Para saber en qué estado está un pedido hecho en la tienda web. Pide el número de pedido." />
                </UiField>
                <UiField label="URL" hint="Usa {consulta} donde va el dato que da el cliente; si no lo pones, se envía como ?q=." :error="infoForm.errors.url" required>
                    <UiInput v-model="infoForm.url" class="font-mono" placeholder="https://mi-sistema.pe/api/pedidos/{consulta}" />
                </UiField>
                <div class="grid gap-4 sm:grid-cols-3">
                    <UiField label="Autenticación"><UiSelect v-model="infoForm.auth_type" :options="authTypes" /></UiField>
                    <UiField v-if="infoForm.auth_type === 'header'" label="Nombre de la cabecera" :error="infoForm.errors.auth_header">
                        <UiInput v-model="infoForm.auth_header" class="font-mono" placeholder="X-Api-Key" />
                    </UiField>
                    <UiField v-if="infoForm.auth_type !== 'none'" :label="infoForm.auth_type === 'bearer' ? 'Token' : 'Valor'" :error="infoForm.errors.auth_secret" :class="infoForm.auth_type === 'bearer' && 'sm:col-span-2'">
                        <UiInput v-model="infoForm.auth_secret" type="password" autocomplete="new-password" class="font-mono" :placeholder="editingInfo?.has_secret ? 'guardado (vacío = no cambiar)' : ''" />
                    </UiField>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <UiField label="Caché (minutos)" hint="0 = consultar siempre." :error="infoForm.errors.cache_minutes"><UiInput v-model.number="infoForm.cache_minutes" type="number" min="0" max="1440" /></UiField>
                    <UiField label="Máximo de caracteres" hint="Lo que pase de aquí se recorta." :error="infoForm.errors.max_chars"><UiInput v-model.number="infoForm.max_chars" type="number" min="200" max="20000" /></UiField>
                </div>
                <UiSwitch v-model="infoForm.needs_query" label="Necesita un dato del cliente" description="Por ejemplo, el número de pedido o el DNI." />
                <UiSwitch v-model="infoForm.is_active" label="Activa" />
            </form>
            <template #footer>
                <UiButton @click="showInfoModal = false">Cancelar</UiButton>
                <UiButton type="submit" form="info-form" variant="primary" :loading="infoForm.processing">Guardar</UiButton>
            </template>
        </UiModal>

        <!-- ================= Modal: probar fuente ================= -->
        <UiModal :show="!!infoTest" :title="infoTest ? `Probar ${infoTest.source.name}` : ''" description="Esto es lo que recibiría la IA (sin caché)." size="lg" @close="infoTest = null">
            <div v-if="infoTest" class="space-y-3">
                <form v-if="infoTest.source.needs_query" class="flex gap-2" @submit.prevent="runInfoTest">
                    <UiInput v-model="infoTest.query" class="flex-1" placeholder="Dato de prueba, ej.: 1024" />
                    <UiButton type="submit" variant="primary" :loading="infoTest.loading">Consultar</UiButton>
                </form>
                <p v-if="infoTest.loading && !infoTest.source.needs_query" class="py-6 text-center text-sm text-fg-subtle">Consultando…</p>
                <UiAlert v-if="infoTest.error" tone="danger">{{ infoTest.error }}</UiAlert>
                <pre v-if="infoTest.content" class="max-h-80 overflow-auto rounded-lg border border-line bg-subtle p-3 text-xs">{{ infoTest.content }}</pre>
            </div>
            <template #footer><UiButton @click="infoTest = null">Cerrar</UiButton></template>
        </UiModal>
    </AuthenticatedLayout>
</template>
