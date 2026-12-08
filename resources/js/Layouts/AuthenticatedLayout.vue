<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ChevronDown, ChevronsLeft, ChevronsRight, Download, LogOut, Menu, Monitor, Moon, Search, Sun, User, WifiOff, X, Keyboard } from 'lucide-vue-next';
import { useAbilities } from '@/composables/useAbilities';
import { usePwa } from '@/composables/usePwa';
import { useTheme } from '@/composables/useTheme';
import { mobileTabs, visibleSections } from '@/Layouts/navigation';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import NotificationBell from '@/Components/NotificationBell.vue';
import CommandPalette from '@/Layouts/partials/CommandPalette.vue';
import Softphone from '@/Components/Phone/Softphone.vue';
import SidebarLink from '@/Layouts/partials/SidebarLink.vue';
import UiAvatar from '@/Components/ui/UiAvatar.vue';
import UiMenu from '@/Components/ui/UiMenu.vue';
import UiMenuItem from '@/Components/ui/UiMenuItem.vue';
import UiModal from '@/Components/ui/UiModal.vue';

/**
 * Estructura del panel: menú lateral (colapsable en escritorio, cajón en el celular),
 * barra superior con búsqueda rápida y barra inferior de accesos en el celular.
 * `fullBleed` deja el contenido a pantalla completa (bandeja de chats, editor de flujos).
 */
const props = defineProps({
    title: { type: String, default: null },
    fullBleed: { type: Boolean, default: false },
    hideMobileTabs: { type: Boolean, default: false },
});

const page = usePage();
const { can } = useAbilities();
const { theme, setTheme } = useTheme();
const palette = ref(null);
const { pwa, promptInstall, canInstall } = usePwa();
const iosHelp = ref(false);

async function install() {
    if (!(await promptInstall())) iosHelp.value = true;
}

const user = computed(() => page.props.auth.user);
const role = computed(() => page.props.auth.rol);
const sections = computed(() => visibleSections(can));
const tabs = computed(() => mobileTabs.filter((t) => !t.can || can(t.can)).slice(0, 4));
const badges = computed(() => ({ unreadChats: page.props.inbox?.unread || 0 }));

const collapsed = ref(readCollapsed());
const drawer = ref(false);

function readCollapsed() {
    try {
        return localStorage.getItem('sidebar:collapsed') === '1';
    } catch {
        return false;
    }
}
watch(collapsed, (v) => {
    try {
        localStorage.setItem('sidebar:collapsed', v ? '1' : '0');
    } catch {
        /* sin almacenamiento */
    }
});

const isActive = (item) => route().current(item.match);
const rail = computed(() => collapsed.value && !drawer.value);

// Menú por grupos: cada grupo se pliega (se recuerda en este navegador), hay
// buscador y hasta 5 accesos fijados arriba.
const MAX_PINS = 5;
const menuQuery = ref('');
const openGroups = ref(readJson('sidebar:open', {}));
const pins = ref(readJson('sidebar:pins', []));

function readJson(key, fallback) {
    try {
        const value = JSON.parse(localStorage.getItem(key) || 'null');
        return value ?? fallback;
    } catch {
        return fallback;
    }
}
function writeJson(key, value) {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        /* sin almacenamiento */
    }
}
const normalize = (text) => (text || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

const allItems = computed(() => sections.value.flatMap((s) => s.items.map((i) => ({ ...i, group: s.label }))));
const pinned = computed(() => pins.value.map((r) => allItems.value.find((i) => i.route === r)).filter(Boolean));
const isPinned = (item) => pins.value.includes(item.route);
const menuResults = computed(() => {
    const q = normalize(menuQuery.value.trim());
    if (!q) return [];
    return allItems.value.filter((i) => normalize(i.label).includes(q) || normalize(i.group).includes(q) || normalize(i.hint).includes(q));
});

const groupActive = (s) => s.items.some(isActive) || (s.hub && route().current(s.hub.match));
const isOpen = (s) => openGroups.value[s.key] ?? groupActive(s);
function toggleGroup(s) {
    openGroups.value = { ...openGroups.value, [s.key]: !isOpen(s) };
    writeJson('sidebar:open', openGroups.value);
}
function togglePin(item) {
    pins.value = isPinned(item) ? pins.value.filter((r) => r !== item.route) : [...pins.value, item.route].slice(-MAX_PINS);
    writeJson('sidebar:pins', pins.value);
}
function openFirstResult() {
    const first = menuResults.value[0];
    if (!first) return;
    menuQuery.value = '';
    router.visit(route(first.route));
}
let off = null;
onMounted(() => (off = router.on('navigate', () => (drawer.value = false))));
onBeforeUnmount(() => off?.());

const themeOptions = [
    { value: 'light', label: 'Claro', icon: Sun },
    { value: 'dark', label: 'Oscuro', icon: Moon },
    { value: 'system', label: 'Sistema', icon: Monitor },
];
const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform);
</script>

<template>
    <Head v-if="title" :title="title" />
    <div class="flex h-[100dvh] overflow-hidden bg-canvas text-fg">
        <!-- Menú lateral (escritorio) y cajón (celular) -->
        <div v-if="drawer" class="fixed inset-0 z-40 bg-overlay/50 lg:hidden" @click="drawer = false" />
        <aside
            :class="[
                'fixed inset-y-0 left-0 z-50 flex w-72 flex-col bg-sidebar text-sidebar-fg transition-[transform,width] duration-200 lg:static lg:translate-x-0',
                drawer ? 'translate-x-0' : '-translate-x-full',
                collapsed ? 'lg:w-[4.25rem]' : 'lg:w-64',
            ]"
            aria-label="Menú principal"
        >
            <div class="flex h-14 shrink-0 items-center gap-2.5 px-4">
                <Link :href="route('dashboard')" class="flex min-w-0 items-center gap-2.5">
                    <ApplicationLogo class="h-8 w-8 shrink-0" />
                    <span v-if="!collapsed || drawer" class="truncate text-sm font-semibold tracking-tight">{{ page.props.appName || 'WhatsApp CRM' }}</span>
                </Link>
                <button type="button" class="ml-auto rounded-lg p-1.5 text-sidebar-muted hover:bg-sidebar-active hover:text-sidebar-fg lg:hidden" aria-label="Cerrar menú" @click="drawer = false">
                    <X class="h-5 w-5" />
                </button>
            </div>

            <div v-if="!rail" class="shrink-0 px-3 pb-2">
                <label class="flex h-9 items-center gap-2 rounded-lg bg-sidebar-active/60 px-2.5 text-sm text-sidebar-muted focus-within:bg-sidebar-active focus-within:text-sidebar-fg">
                    <Search class="h-4 w-4 shrink-0" />
                    <input
                        v-model="menuQuery"
                        type="search"
                        placeholder="Buscar en el menú"
                        aria-label="Buscar en el menú"
                        class="w-full border-0 bg-transparent p-0 text-sm text-sidebar-fg placeholder:text-sidebar-muted focus:ring-0"
                        @keydown.enter.prevent="openFirstResult"
                        @keydown.esc="menuQuery = ''"
                    />
                </label>
            </div>

            <nav class="flex-1 overflow-y-auto px-3 pb-4 pt-1 scrollbar-none">
                <!-- Riel (menú contraído): solo íconos -->
                <template v-if="rail">
                    <div v-for="section in sections" :key="section.key" class="mb-2 space-y-0.5 border-b border-sidebar-active pb-2 last:border-0">
                        <SidebarLink v-if="section.hub" :item="section.hub" :active="groupActive(section)" rail />
                        <template v-else>
                            <SidebarLink v-for="item in section.items" :key="item.route" :item="item" :active="isActive(item)" :badge="item.badge ? badges[item.badge] : null" rail />
                        </template>
                    </div>
                </template>

                <!-- Resultados de búsqueda -->
                <template v-else-if="menuQuery.trim()">
                    <ul class="space-y-0.5">
                        <li v-for="item in menuResults" :key="item.route">
                            <SidebarLink :item="item" :active="isActive(item)" :hint="item.group" :pinned="isPinned(item)" @pin="togglePin" />
                        </li>
                    </ul>
                    <p v-if="!menuResults.length" class="px-2.5 py-3 text-xs text-sidebar-muted">Nada coincide con «{{ menuQuery }}».</p>
                </template>

                <template v-else>
                    <div v-if="pinned.length" class="mb-3">
                        <p class="mb-1 px-2.5 text-2xs font-semibold uppercase tracking-wider text-sidebar-muted/80">Fijados</p>
                        <ul class="space-y-0.5">
                            <li v-for="item in pinned" :key="'pin-' + item.route">
                                <SidebarLink :item="item" :active="isActive(item)" :badge="item.badge ? badges[item.badge] : null" pinned @pin="togglePin" />
                            </li>
                        </ul>
                    </div>

                    <div v-for="section in sections" :key="section.key" class="mb-1">
                        <!-- Configuración: una sola entrada que abre su página -->
                        <SidebarLink v-if="section.hub" :item="section.hub" :active="groupActive(section)" :pinnable="false" />

                        <!-- Sin título o con una sola opción: sin plegar -->
                        <ul v-else-if="!section.label || section.items.length === 1" class="space-y-0.5">
                            <li v-for="item in section.items" :key="item.route">
                                <SidebarLink :item="item" :active="isActive(item)" :badge="item.badge ? badges[item.badge] : null" :pinned="isPinned(item)" @pin="togglePin" />
                            </li>
                        </ul>

                        <template v-else>
                            <button
                                type="button"
                                class="flex w-full items-center gap-2 rounded-lg px-2.5 py-1.5 text-2xs font-semibold uppercase tracking-wider text-sidebar-muted/80 hover:text-sidebar-fg"
                                :aria-expanded="isOpen(section)"
                                @click="toggleGroup(section)"
                            >
                                <span class="flex-1 text-left">{{ section.label }}</span>
                                <span v-if="!isOpen(section) && section.items.some((i) => i.badge && badges[i.badge])" class="h-1.5 w-1.5 rounded-full bg-primary" />
                                <ChevronDown :class="['h-3.5 w-3.5 transition-transform', !isOpen(section) && '-rotate-90']" />
                            </button>
                            <ul v-show="isOpen(section)" class="mb-2 space-y-0.5">
                                <li v-for="item in section.items" :key="item.route">
                                    <SidebarLink :item="item" :active="isActive(item)" :badge="item.badge ? badges[item.badge] : null" :pinned="isPinned(item)" @pin="togglePin" />
                                </li>
                            </ul>
                        </template>
                    </div>
                </template>
            </nav>

            <div class="hidden shrink-0 border-t border-sidebar-active p-3 lg:block">
                <button
                    type="button"
                    class="flex w-full items-center gap-2 rounded-lg px-2.5 py-2 text-xs text-sidebar-muted hover:bg-sidebar-active hover:text-sidebar-fg"
                    :aria-label="collapsed ? 'Expandir menú' : 'Contraer menú'"
                    @click="collapsed = !collapsed"
                >
                    <component :is="collapsed ? ChevronsRight : ChevronsLeft" class="h-4 w-4" />
                    <span v-if="!collapsed">Contraer menú</span>
                </button>
            </div>
        </aside>

        <!-- Columna principal -->
        <div class="flex min-w-0 flex-1 flex-col">
            <header class="z-30 flex h-14 shrink-0 items-center gap-2 border-b border-line bg-surface/90 px-3 backdrop-blur sm:px-4">
                <button type="button" class="rounded-lg p-2 text-fg-muted hover:bg-subtle lg:hidden" aria-label="Abrir menú" @click="drawer = true">
                    <Menu class="h-5 w-5" />
                </button>
                <div class="min-w-0 flex-1">
                    <slot name="topbar">
                        <h1 v-if="title" class="truncate text-sm font-semibold text-fg">{{ title }}</h1>
                    </slot>
                </div>

                <button
                    type="button"
                    class="hidden h-9 w-64 items-center gap-2 rounded-lg border border-line bg-canvas px-3 text-sm text-fg-subtle hover:border-line-strong md:flex"
                    @click="palette?.show()"
                >
                    <Search class="h-4 w-4" />
                    <span class="flex-1 text-left">Buscar…</span>
                    <kbd class="ui-kbd">{{ isMac ? '⌘' : 'Ctrl' }}</kbd><kbd class="ui-kbd">K</kbd>
                </button>
                <button type="button" class="rounded-lg p-2 text-fg-muted hover:bg-subtle md:hidden" aria-label="Buscar" @click="palette?.show()">
                    <Search class="h-5 w-5" />
                </button>

                <NotificationBell />

                <UiMenu width="w-64">
                    <template #trigger>
                        <button type="button" class="flex items-center gap-2 rounded-lg p-1 hover:bg-subtle" aria-label="Menú de usuario">
                            <UiAvatar :name="user.name" size="sm" />
                        </button>
                    </template>
                    <div class="px-2.5 pb-2 pt-1.5">
                        <p class="truncate text-sm font-medium text-fg">{{ user.name }}</p>
                        <p class="truncate text-xs text-fg-subtle">{{ user.email }}</p>
                        <p v-if="role" class="mt-1 text-2xs font-medium uppercase tracking-wide text-primary">{{ role }}</p>
                    </div>
                    <div class="my-1 border-t border-line" />
                    <div class="px-2.5 py-1.5">
                        <p class="mb-1.5 text-2xs font-medium uppercase tracking-wide text-fg-subtle">Tema</p>
                        <div class="grid grid-cols-3 gap-1 rounded-lg bg-subtle p-0.5" @click.stop>
                            <button
                                v-for="o in themeOptions"
                                :key="o.value"
                                type="button"
                                :class="['flex flex-col items-center gap-0.5 rounded-md py-1.5 text-2xs', theme === o.value ? 'bg-surface text-fg shadow-sm' : 'text-fg-muted hover:text-fg']"
                                @click="setTheme(o.value)"
                            >
                                <component :is="o.icon" class="h-4 w-4" />{{ o.label }}
                            </button>
                        </div>
                    </div>
                    <div class="my-1 border-t border-line" />
                    <UiMenuItem :href="route('profile.edit')" :icon="User">Mi perfil</UiMenuItem>
                    <UiMenuItem v-if="canInstall()" :icon="Download" @click="install">Instalar app</UiMenuItem>
                    <UiMenuItem :icon="Keyboard" @click="palette?.show()">Búsqueda rápida <template #trailing><kbd class="ui-kbd">Ctrl K</kbd></template></UiMenuItem>
                    <UiMenuItem :href="route('logout')" method="post" :icon="LogOut" danger>Cerrar sesión</UiMenuItem>
                </UiMenu>
            </header>

            <div v-if="!pwa.online" class="flex items-center justify-center gap-2 bg-warning-soft px-4 py-1.5 text-xs font-medium text-fg" role="status">
                <WifiOff class="h-3.5 w-3.5" /> Sin conexión: lo que ves puede no estar al día.
            </div>

            <main :class="['min-h-0 flex-1', fullBleed ? 'flex flex-col overflow-hidden' : 'overflow-y-auto', !hideMobileTabs && 'pb-16 lg:pb-0']">
                <div v-if="!fullBleed" class="mx-auto w-full max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
                    <slot />
                </div>
                <slot v-else />
            </main>
        </div>

        <!-- Barra inferior (celular) -->
        <nav
            v-if="!hideMobileTabs"
            class="safe-bottom fixed inset-x-0 bottom-0 z-30 grid border-t border-line bg-surface/95 backdrop-blur lg:hidden"
            :style="{ gridTemplateColumns: `repeat(${tabs.length + 1}, minmax(0, 1fr))` }"
            aria-label="Accesos rápidos"
        >
            <Link
                v-for="t in tabs"
                :key="t.route"
                :href="route(t.route)"
                :class="['relative flex h-14 flex-col items-center justify-center gap-0.5 text-2xs font-medium', route().current(t.match) ? 'text-primary' : 'text-fg-subtle']"
            >
                <component :is="t.icon" class="h-5 w-5" />
                {{ t.label }}
                <span v-if="t.badge && badges[t.badge]" class="absolute right-1/2 top-1.5 translate-x-4 rounded-full bg-primary px-1 text-2xs font-semibold leading-4 text-primary-fg">{{ badges[t.badge] }}</span>
            </Link>
            <button type="button" class="flex h-14 flex-col items-center justify-center gap-0.5 text-2xs font-medium text-fg-subtle" @click="drawer = true">
                <Menu class="h-5 w-5" /> Menú
            </button>
        </nav>

        <CommandPalette ref="palette" />
        <Softphone v-if="page.props.telephony?.browser" />
        <UiModal :show="iosHelp" title="Instalar en iPhone o iPad" size="sm" @close="iosHelp = false">
            <ol class="list-decimal space-y-2 pl-5 text-sm text-fg-muted">
                <li>Abre el panel en <strong class="text-fg">Safari</strong>.</li>
                <li>Toca <strong class="text-fg">Compartir</strong> (el cuadrado con la flecha hacia arriba).</li>
                <li>Elige <strong class="text-fg">Agregar a inicio</strong> y confirma.</li>
            </ol>
            <p class="mt-3 text-xs text-fg-subtle">Para recibir avisos en el iPhone, abre la app desde ese ícono y activa las notificaciones en Mi perfil.</p>
        </UiModal>
        <FlashBanner />
    </div>
</template>
