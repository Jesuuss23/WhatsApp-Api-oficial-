<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { FileText, Folder, Image as ImageIcon, Link2, Paperclip, Pencil, Plus, Trash2, Type, Upload, X, Zap } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput, UiModal, UiSelect, UiTabs, UiTextarea } from '@/Components/ui';

const props = defineProps({
    categorias: Array,
    comandos: Array,
    archivos: Array,
    links: Array,
});

const tabs = computed(() => [
    { value: 'comandos', label: 'Comandos', icon: Zap, count: props.comandos.length },
    { value: 'categorias', label: 'Categorías', icon: Folder, count: props.categorias.length },
    { value: 'archivos', label: 'Archivos y links', icon: Paperclip },
]);
const activeTab = ref('comandos');

const tipos = {
    texto: { label: 'Texto', icon: Type },
    imagen: { label: 'Imagen', icon: ImageIcon },
    documento: { label: 'Documento', icon: FileText },
    link: { label: 'Link', icon: Link2 },
};
const tipoOptions = Object.entries(tipos).map(([value, t]) => ({ value, label: t.label }));
const categoriaOptions = computed(() => props.categorias.map((c) => ({ value: c.id, label: c.nombre })));

// ---------- Categorías ----------
const formCategoria = useForm({ nombre: '', icono: '' });
const editingCategoria = ref(null);

function openEditCategoria(cat) {
    editingCategoria.value = cat;
    formCategoria.clearErrors();
    formCategoria.nombre = cat.nombre;
    formCategoria.icono = cat.icono;
}
function cancelCategoria() {
    editingCategoria.value = null;
    formCategoria.reset();
    formCategoria.clearErrors();
}
function saveCategoria() {
    const done = { preserveScroll: true, onSuccess: cancelCategoria };
    editingCategoria.value
        ? formCategoria.put(route('admin.quick-replies.categories.update', editingCategoria.value.id), done)
        : formCategoria.post(route('admin.quick-replies.categories.store'), done);
}
function deleteCategoria(cat) {
    if (confirm(`¿Eliminar la categoría “${cat.nombre}”? Sus comandos quedarán sin categoría.`)) {
        router.delete(route('admin.quick-replies.categories.destroy', cat.id), { preserveScroll: true });
    }
}

// ---------- Comandos ----------
const categoriaFiltro = ref(null);
const tipoFiltro = ref('todos');
const tipoFiltroOptions = [{ value: 'todos', label: 'Todos los tipos' }, ...tipoOptions];

const formComando = useForm({
    atajo: '',
    titulo: '',
    mensaje: '',
    tipo: 'texto',
    category_id: null,
    archivo_id: null,
    link_id: null,
});
const editingComando = ref(null);
const showComandoModal = ref(false);

function openCreateComando() {
    editingComando.value = null;
    formComando.reset();
    formComando.clearErrors();
    showComandoModal.value = true;
}
function openEditComando(cmd) {
    editingComando.value = cmd;
    formComando.clearErrors();
    formComando.atajo = cmd.atajo;
    formComando.titulo = cmd.titulo;
    formComando.mensaje = cmd.mensaje;
    formComando.tipo = cmd.tipo;
    formComando.category_id = cmd.category_id;
    formComando.archivo_id = cmd.archivo_id;
    formComando.link_id = cmd.link_id ?? null;
    showComandoModal.value = true;
}
function closeComandoModal() {
    showComandoModal.value = false;
    editingComando.value = null;
}
function saveComando() {
    const done = { preserveScroll: true, onSuccess: closeComandoModal };
    editingComando.value
        ? formComando.put(route('admin.quick-replies.update', editingComando.value.id), done)
        : formComando.post(route('admin.quick-replies.store'), done);
}
function deleteComando(cmd) {
    if (confirm(`¿Eliminar el comando ${cmd.atajo}?`)) {
        router.delete(route('admin.quick-replies.destroy', cmd.id), { preserveScroll: true });
    }
}

const archivosDelTipo = computed(() =>
    props.archivos.filter((a) => a.tipo_archivo === formComando.tipo).map((a) => ({ value: a.id, label: a.nombre_original })),
);
const linkOptions = computed(() => props.links.map((l) => ({ value: l.id, label: `${l.titulo} (${l.url})` })));

const comandosFiltrados = computed(() => {
    let cmds = props.comandos;
    if (categoriaFiltro.value) cmds = cmds.filter((c) => c.category_id == categoriaFiltro.value);
    if (tipoFiltro.value !== 'todos') cmds = cmds.filter((c) => c.tipo === tipoFiltro.value);
    const grouped = {};
    cmds.forEach((cmd) => {
        const cat = cmd.category ? cmd.category.nombre : 'Sin categoría';
        (grouped[cat] ||= []).push(cmd);
    });
    return grouped;
});

// ---------- Archivos y links ----------
const archivoSubTab = ref('documento');
const subTabs = [
    { value: 'documento', label: 'Documentos', icon: FileText },
    { value: 'imagen', label: 'Imágenes', icon: ImageIcon },
    { value: 'link', label: 'Links', icon: Link2 },
];

const formArchivo = useForm({ file: null, tipo_archivo: 'documento' });
const showArchivoModal = ref(false);

function openUploadArchivo(tipo) {
    formArchivo.reset();
    formArchivo.clearErrors();
    formArchivo.tipo_archivo = tipo;
    showArchivoModal.value = true;
}
function uploadArchivo() {
    formArchivo.post(route('admin.quick-replies.files.upload'), {
        preserveScroll: true,
        onSuccess: () => (showArchivoModal.value = false),
    });
}
function deleteArchivo(arch) {
    if (confirm(`¿Eliminar “${arch.nombre_original}”?`)) {
        router.delete(route('admin.quick-replies.files.destroy', arch.id), { preserveScroll: true });
    }
}

const formLink = useForm({ url: '' });
const showLinkModal = ref(false);

function openLinkModal() {
    formLink.reset();
    formLink.clearErrors();
    showLinkModal.value = true;
}
function saveLink() {
    formLink.post(route('admin.quick-replies.links.store'), {
        preserveScroll: true,
        onSuccess: () => (showLinkModal.value = false),
    });
}
function deleteLink(link) {
    if (confirm(`¿Eliminar el link “${link.titulo}”?`)) {
        router.delete(route('admin.quick-replies.links.destroy', link.id), { preserveScroll: true });
    }
}

const archivosVisibles = computed(() => props.archivos.filter((a) => a.tipo_archivo === archivoSubTab.value));
</script>

<template>
    <AuthenticatedLayout title="Respuestas rápidas">
        <PageHeader title="Respuestas rápidas" description="Mensajes listos que los asesores envían escribiendo “/” en el chat.">
            <UiButton v-if="activeTab === 'comandos'" variant="primary" :icon="Plus" @click="openCreateComando">Nuevo comando</UiButton>
            <template v-else-if="activeTab === 'archivos'">
                <UiButton :icon="Upload" @click="openUploadArchivo(archivoSubTab === 'imagen' ? 'imagen' : 'documento')">Subir archivo</UiButton>
                <UiButton :icon="Link2" @click="openLinkModal">Agregar link</UiButton>
            </template>
        </PageHeader>

        <UiTabs v-model="activeTab" :options="tabs" variant="underline" class="mb-4" />

        <!-- Comandos -->
        <template v-if="activeTab === 'comandos'">
            <div class="mb-4 flex flex-wrap gap-2">
                <UiSelect v-model="categoriaFiltro" :options="categoriaOptions" placeholder="Todas las categorías" class="w-auto" aria-label="Categoría" />
                <UiSelect v-model="tipoFiltro" :options="tipoFiltroOptions" class="w-auto" aria-label="Tipo" />
            </div>

            <UiCard v-if="!Object.keys(comandosFiltrados).length">
                <UiEmpty :icon="Zap" title="No hay comandos" :description="comandos.length ? 'Prueba con otros filtros.' : 'Crea el primero, por ejemplo /precios o /horario.'">
                    <UiButton v-if="!comandos.length" variant="primary" :icon="Plus" @click="openCreateComando">Crear comando</UiButton>
                </UiEmpty>
            </UiCard>

            <div class="space-y-5">
                <section v-for="(cmds, categoria) in comandosFiltrados" :key="categoria">
                    <h2 class="mb-2 text-2xs font-semibold uppercase tracking-wide text-fg-subtle">{{ categoria }} · {{ cmds.length }}</h2>
                    <UiCard :padded="false">
                        <ul class="divide-y divide-line">
                            <li v-for="cmd in cmds" :key="cmd.id" class="flex items-start gap-3 px-4 py-3">
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <code class="rounded-md bg-primary-soft px-1.5 py-0.5 font-mono text-xs font-medium text-primary">{{ cmd.atajo }}</code>
                                        <UiBadge size="xs" :icon="tipos[cmd.tipo]?.icon">{{ tipos[cmd.tipo]?.label ?? cmd.tipo }}</UiBadge>
                                        <span v-if="cmd.titulo" class="text-sm font-medium text-fg">{{ cmd.titulo }}</span>
                                    </div>
                                    <p class="mt-1 line-clamp-2 whitespace-pre-line break-words text-sm text-fg-muted">{{ cmd.mensaje }}</p>
                                    <p v-if="cmd.archivo" class="mt-1 flex items-center gap-1 text-xs text-fg-subtle"><Paperclip class="h-3 w-3" /><span class="truncate">{{ cmd.archivo.nombre_original }}</span></p>
                                </div>
                                <div class="flex shrink-0 gap-1">
                                    <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openEditComando(cmd)" />
                                    <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deleteComando(cmd)" />
                                </div>
                            </li>
                        </ul>
                    </UiCard>
                </section>
            </div>
        </template>

        <!-- Categorías -->
        <div v-if="activeTab === 'categorias'" class="space-y-4">
            <UiCard :title="editingCategoria ? 'Editar categoría' : 'Nueva categoría'">
                <form class="flex flex-col gap-3 sm:flex-row sm:items-start" @submit.prevent="saveCategoria">
                    <UiField :error="formCategoria.errors.nombre" class="flex-1"><UiInput v-model="formCategoria.nombre" placeholder="Nombre de la categoría" required aria-label="Nombre" /></UiField>
                    <UiField :error="formCategoria.errors.icono" class="sm:w-32"><UiInput v-model="formCategoria.icono" maxlength="10" placeholder="Ícono (opcional)" aria-label="Ícono" /></UiField>
                    <div class="flex gap-2">
                        <UiButton v-if="editingCategoria" :icon="X" @click="cancelCategoria">Cancelar</UiButton>
                        <UiButton type="submit" variant="primary" :icon="editingCategoria ? null : Plus" :loading="formCategoria.processing">{{ editingCategoria ? 'Guardar' : 'Agregar' }}</UiButton>
                    </div>
                </form>
            </UiCard>

            <UiCard v-if="!categorias.length"><UiEmpty :icon="Folder" title="Aún no hay categorías" compact /></UiCard>
            <div v-else class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="cat in categorias" :key="cat.id" :class="['flex items-center gap-3 rounded-xl border bg-surface p-3.5 shadow-card', editingCategoria?.id === cat.id ? 'border-primary' : 'border-line']">
                    <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-subtle text-base">
                        <template v-if="cat.icono">{{ cat.icono }}</template>
                        <Folder v-else class="h-4 w-4 text-fg-subtle" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-fg">{{ cat.nombre }}</p>
                        <p class="text-xs text-fg-subtle">{{ cat.quick_replies_count }} comandos</p>
                    </div>
                    <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar" @click="openEditCategoria(cat)" />
                    <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deleteCategoria(cat)" />
                </div>
            </div>
        </div>

        <!-- Archivos y links -->
        <div v-if="activeTab === 'archivos'" class="space-y-4">
            <UiTabs v-model="archivoSubTab" :options="subTabs" />

            <template v-if="archivoSubTab !== 'link'">
                <UiCard v-if="!archivosVisibles.length">
                    <UiEmpty :icon="archivoSubTab === 'imagen' ? ImageIcon : FileText" :title="archivoSubTab === 'imagen' ? 'No hay imágenes' : 'No hay documentos'" compact>
                        <UiButton :icon="Upload" @click="openUploadArchivo(archivoSubTab)">Subir</UiButton>
                    </UiEmpty>
                </UiCard>
                <div v-else class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    <div v-for="arch in archivosVisibles" :key="arch.id" class="group overflow-hidden rounded-xl border border-line bg-surface shadow-card">
                        <div class="flex h-28 items-center justify-center bg-subtle">
                            <img v-if="arch.tipo_archivo === 'imagen'" :src="'/storage/' + arch.ruta_archivo" :alt="arch.nombre_original" loading="lazy" class="h-full w-full object-cover" />
                            <FileText v-else class="h-10 w-10 text-fg-subtle" />
                        </div>
                        <div class="flex items-center gap-1 p-2">
                            <p class="min-w-0 flex-1 truncate text-xs font-medium text-fg" :title="arch.nombre_original">{{ arch.nombre_original }}</p>
                            <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deleteArchivo(arch)" />
                        </div>
                    </div>
                </div>
            </template>

            <template v-else>
                <UiCard v-if="!links.length">
                    <UiEmpty :icon="Link2" title="No hay links" compact><UiButton :icon="Plus" @click="openLinkModal">Agregar link</UiButton></UiEmpty>
                </UiCard>
                <div v-else class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="link in links" :key="link.id" class="overflow-hidden rounded-xl border border-line bg-surface shadow-card">
                        <div class="flex h-28 items-center justify-center bg-subtle">
                            <img v-if="link.imagen" :src="link.imagen" alt="" loading="lazy" class="h-full w-full object-cover" />
                            <Link2 v-else class="h-8 w-8 text-fg-subtle" />
                        </div>
                        <div class="flex items-start gap-2 p-3">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-fg">{{ link.titulo }}</p>
                                <a :href="link.url" target="_blank" rel="noopener" class="block truncate font-mono text-xs text-fg-subtle hover:text-primary">{{ link.url }}</a>
                            </div>
                            <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar" @click="deleteLink(link)" />
                        </div>
                    </div>
                </div>
            </template>
        </div>

        <!-- Modal comando -->
        <UiModal :show="showComandoModal" :title="editingComando ? 'Editar comando' : 'Nuevo comando'" @close="closeComandoModal">
            <form id="cmd-form" class="space-y-4" @submit.prevent="saveComando">
                <div class="grid gap-3 sm:grid-cols-2">
                    <UiField label="Atajo" :error="formComando.errors.atajo" required><UiInput v-model="formComando.atajo" placeholder="/precios" class="font-mono" required /></UiField>
                    <UiField label="Título" :error="formComando.errors.titulo"><UiInput v-model="formComando.titulo" placeholder="Cómo aparece en el menú" /></UiField>
                    <UiField label="Categoría" :error="formComando.errors.category_id"><UiSelect v-model="formComando.category_id" :options="categoriaOptions" placeholder="Sin categoría" /></UiField>
                    <UiField label="Tipo" :error="formComando.errors.tipo"><UiSelect v-model="formComando.tipo" :options="tipoOptions" /></UiField>
                </div>
                <UiField label="Mensaje" :error="formComando.errors.mensaje" required>
                    <UiTextarea v-model="formComando.mensaje" rows="4" placeholder="Mensaje que se enviará al cliente…" />
                </UiField>
                <UiField v-if="formComando.tipo === 'imagen' || formComando.tipo === 'documento'" label="Archivo adjunto" :error="formComando.errors.archivo_id"
                    :hint="archivosDelTipo.length ? null : 'Primero sube el archivo en la pestaña Archivos y links.'">
                    <UiSelect v-model="formComando.archivo_id" :options="archivosDelTipo" placeholder="Seleccionar archivo" />
                </UiField>
                <UiField v-if="formComando.tipo === 'link'" label="Link" :error="formComando.errors.link_id" :hint="links.length ? null : 'Primero agrega el link en la pestaña Archivos y links.'">
                    <UiSelect v-model="formComando.link_id" :options="linkOptions" placeholder="Seleccionar link" />
                </UiField>
            </form>
            <template #footer>
                <UiButton @click="closeComandoModal">Cancelar</UiButton>
                <UiButton type="submit" form="cmd-form" variant="primary" :loading="formComando.processing">Guardar</UiButton>
            </template>
        </UiModal>

        <!-- Modal archivo -->
        <UiModal :show="showArchivoModal" :title="formArchivo.tipo_archivo === 'imagen' ? 'Subir imagen' : 'Subir documento'" size="sm" @close="showArchivoModal = false">
            <form id="file-form" class="space-y-4" @submit.prevent="uploadArchivo">
                <UiField label="Tipo"><UiSelect v-model="formArchivo.tipo_archivo" :options="[{ value: 'documento', label: 'Documento' }, { value: 'imagen', label: 'Imagen' }]" /></UiField>
                <UiField label="Archivo" :error="formArchivo.errors.file">
                    <input
                        type="file"
                        :accept="formArchivo.tipo_archivo === 'imagen' ? 'image/*' : undefined"
                        class="ui-input py-1.5 text-xs file:mr-2 file:rounded-md file:border-0 file:bg-primary-soft file:px-2 file:py-1 file:text-xs file:font-medium file:text-primary"
                        @input="formArchivo.file = $event.target.files[0]"
                    />
                </UiField>
            </form>
            <template #footer>
                <UiButton @click="showArchivoModal = false">Cancelar</UiButton>
                <UiButton type="submit" form="file-form" variant="primary" :loading="formArchivo.processing">Subir</UiButton>
            </template>
        </UiModal>

        <!-- Modal link -->
        <UiModal :show="showLinkModal" title="Agregar link" description="Se obtiene el título y la imagen de vista previa automáticamente." size="sm" @close="showLinkModal = false">
            <form id="link-form" @submit.prevent="saveLink">
                <UiField label="URL pública" :error="formLink.errors.url"><UiInput v-model="formLink.url" type="url" placeholder="https://…" required autofocus /></UiField>
            </form>
            <template #footer>
                <UiButton @click="showLinkModal = false">Cancelar</UiButton>
                <UiButton type="submit" form="link-form" variant="primary" :loading="formLink.processing">Guardar</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
