<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ChevronsLeft, ChevronsRight, Download, LogOut, Menu, Monitor, Moon, Search, Sun, User, WifiOff, X, Keyboard } from 'lucide-vue-next';
import { useAbilities } from '@/composables/useAbilities';
import { usePwa } from '@/composables/usePwa';
import { useTheme } from '@/composables/useTheme';
import { mobileTabs, visibleSections } from '@/Layouts/navigation';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import NotificationBell from '@/Components/NotificationBell.vue';
import CommandPalette from '@/Layouts/partials/CommandPalette.vue';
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

            <nav class="flex-1 space-y-5 overflow-y-auto px-3 pb-4 pt-2 scrollbar-none">
                <div v-for="(section, si) in sections" :key="si">
                    <p v-if="section.label && (!collapsed || drawer)" class="mb-1 px-2.5 text-2xs font-semibold uppercase tracking-wider text-sidebar-muted/80">
                        {{ section.label }}
                    </p>
                    <div v-else-if="section.label" class="mx-2.5 mb-2 border-t border-sidebar-active" />
                    <ul class="space-y-0.5">
                        <li v-for="item in section.items" :key="item.route">
                            <Link
                                :href="route(item.route)"
                                :title="collapsed && !drawer ? item.label : undefined"
                                :aria-current="isActive(item) ? 'page' : undefined"
                                :class="[
                                    'group relative flex items-center gap-3 rounded-lg px-2.5 py-2 text-sm transition-colors',
                                    isActive(item) ? 'bg-sidebar-active font-medium text-white' : 'text-sidebar-muted hover:bg-sidebar-active/60 hover:text-sidebar-fg',
                                ]"
                            >
                                <span v-if="isActive(item)" class="absolute inset-y-1.5 left-0 w-0.5 rounded-full bg-primary" />
                                <component :is="item.icon" class="h-[18px] w-[18px] shrink-0" />
                                <span v-if="!collapsed || drawer" class="flex-1 truncate">{{ item.label }}</span>
                                <span
                                    v-if="item.badge && badges[item.badge]"
                                    :class="[
                                        'rounded-full bg-primary text-2xs font-semibold text-primary-fg tabular-nums',
                                        collapsed && !drawer ? 'absolute right-1 top-1 h-2 w-2 p-0 text-[0]' : 'px-1.5 py-px',
                                    ]"
                                >{{ badges[item.badge] }}</span>
                            </Link>
                        </li>
                    </ul>
                </div>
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
