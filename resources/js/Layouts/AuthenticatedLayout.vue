<script setup>
import { ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import { Link } from '@inertiajs/vue3';
import { useAbilities } from '@/composables/useAbilities';
import FlashBanner from '@/Components/FlashBanner.vue';
import NotificationBell from '@/Components/NotificationBell.vue';

const showingNavigationDropdown = ref(false);
const { can, hasAny } = useAbilities();
</script>

<template>
    <div class="min-h-screen bg-gray-100 font-sans antialiased">
        <!-- 🎨 BARRA SUPERIOR (Cambia bg-slate-900 por el color que prefieras, p. ej. bg-neutral-900 o bg-indigo-950) -->
        <nav class="bg-slate-900 border-b border-slate-800 text-white sticky top-0 z-40 shadow-md">
            
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="flex h-16 justify-between items-center">
                    
                    <div class="flex items-center space-x-6">
                        <!-- Logo -->
                        <div class="flex shrink-0 items-center">
                            <Link :href="route('dashboard')">
                                <ApplicationLogo class="block h-9 w-auto" />
                            </Link>
                        </div>

                        <!-- Links Escritorio -->
                        <div class="hidden sm:flex sm:items-center sm:space-x-1 text-xs font-semibold">
                            
                            <NavLink :href="route('dashboard')" :active="route().current('dashboard')" class="!text-slate-200 hover:!text-white">
                                📊 Dashboard
                            </NavLink>

                            <NavLink v-if="can('chat')" :href="route('chat.index')" :active="route().current('chat.index')" class="!text-slate-200 hover:!text-white">
                                💬 Chats
                            </NavLink>

                            <NavLink v-if="can('delivery')" :href="route('delivery.index')" :active="route().current('delivery.index')" class="!text-slate-200 hover:!text-white">
                                🛵 Delivery
                            </NavLink>

                            <NavLink :href="route('internal-chat.index')" :active="route().current('internal-chat.*')" class="!text-slate-200 hover:!text-white">
                                👥 Equipo
                            </NavLink>

                            <NavLink v-if="can('automations.manage')" :href="route('automations.index')" :active="route().current('automations.index')" class="!text-slate-200 hover:!text-white">
                                ⚡ Automatizaciones
                            </NavLink>

                            <!-- 🤖 Inteligencia Artificial -->
                            <Dropdown v-if="can('ai.manage')" align="left" width="48">
                                <template #trigger>
                                    <button class="inline-flex items-center rounded-xl bg-slate-800/80 hover:bg-slate-800 px-3 py-2 text-xs font-bold text-slate-200 hover:text-white transition-all focus:outline-none gap-1 border border-slate-700/50">
                                        <span>🤖 IA</span>
                                        <svg class="h-3.5 w-3.5 opacity-60" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                            <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                        </svg>
                                    </button>
                                </template>
                                <template #content>
                                    <DropdownLink v-if="can('ai.manage')" :href="route('ai-settings.index')" :active="route().current('ai-settings.index')">
                                        ⚙️ Configuración IA
                                    </DropdownLink>
                                    <DropdownLink v-if="can('ai.manage')" :href="route('ai-prompt.edit')" :active="route().current('ai-prompt.edit')">
                                        🧠 Prompt y simulador
                                    </DropdownLink>
                                    <DropdownLink v-if="can('ai.manage')" :href="route('ia-sections.index')" :active="route().current('ia-sections.index')">
                                        📚 Recursos e Información
                                    </DropdownLink>
                                    <DropdownLink v-if="can('ai.manage')" :href="route('ai-turns.index')" :active="route().current('ai-turns.index')">
                                        📜 Registro de la IA
                                    </DropdownLink>
                                </template>
                            </Dropdown>

                            <!-- 🚨 Alertas -->
                            <NavLink v-if="can('alerts')" :href="route('ai-alerts.index')" :active="route().current('ai-alerts.index')" class="!text-slate-200 hover:!text-white">
                                🚨 Alertas
                            </NavLink>

                            <!-- 🏷️ Etiquetas -->
                            <Dropdown v-if="can('tags.manage')" align="left" width="48">
                                <template #trigger>
                                    <button class="inline-flex items-center rounded-xl bg-slate-800/80 hover:bg-slate-800 px-3 py-2 text-xs font-bold text-slate-200 hover:text-white transition-all focus:outline-none gap-1 border border-slate-700/50">
                                        <span>🏷️ Etiquetas</span>
                                        <svg class="h-3.5 w-3.5 opacity-60" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                            <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                        </svg>
                                    </button>
                                </template>
                                <template #content>
                                    <DropdownLink v-if="can('tags.manage')" :href="route('tags.index')" :active="route().current('tags.index')">
                                        🏷️ Gestionar Etiquetas
                                    </DropdownLink>
                                    <DropdownLink v-if="can('tags.manage')" :href="route('admin.tag-rules.index')" :active="route().current('admin.tag-rules.index')">
                                        🎯 Reglas de Asignación
                                    </DropdownLink>
                                </template>
                            </Dropdown>

                            <!-- 📦 Más herramientas -->
                            <Dropdown v-if="hasAny(['products.manage', 'quick-replies.manage', 'files', 'reports', 'contacts.export', 'users.manage', 'whatsapp.manage', 'payments', 'payments.manage', 'alerts.manage'])" align="left" width="48">
                                <template #trigger>
                                    <button class="inline-flex items-center rounded-xl bg-slate-800/80 hover:bg-slate-800 px-3 py-2 text-xs font-bold text-slate-200 hover:text-white transition-all focus:outline-none gap-1 border border-slate-700/50">
                                        <span>📦 Herramientas</span>
                                        <svg class="h-3.5 w-3.5 opacity-60" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                            <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                        </svg>
                                    </button>
                                </template>
                                <template #content>
                                    <DropdownLink v-if="can('products.manage')" :href="route('admin.products.index')" :active="route().current('admin.products.index')">
                                        🛍️ Productos
                                    </DropdownLink>
                                    <DropdownLink v-if="can('quick-replies.manage')" :href="route('admin.quick-replies.index')" :active="route().current('admin.quick-replies.index')">
                                        ⚡ Comandos Rápidos
                                    </DropdownLink>
                                    <DropdownLink v-if="can('files')" :href="route('files.index')" :active="route().current('files.index')">
                                        📁 Galería de Archivos
                                    </DropdownLink>
                                    <DropdownLink v-if="can('reports')" :href="route('reports.index')" :active="route().current('reports.index')">
                                        📈 Reportes
                                    </DropdownLink>
                                    <DropdownLink v-if="can('contacts.export')" :href="route('admin.exports.index')" :active="route().current('admin.exports.index')">
                                        📊 Exportación de Datos
                                    </DropdownLink>
                                    <DropdownLink v-if="can('payments')" :href="route('payments.index')" :active="route().current('payments.*')">
                                        💰 Pagos
                                    </DropdownLink>
                                    <DropdownLink v-if="can('payments.manage')" :href="route('settings.culqi.edit')" :active="route().current('settings.culqi.*')">
                                        💳 Pasarela Culqi
                                    </DropdownLink>
                                    <DropdownLink v-if="can('alerts.manage')" :href="route('settings.alerts.edit')" :active="route().current('settings.alerts.*')">
                                        🔔 Reglas de alertas
                                    </DropdownLink>
                                    <DropdownLink v-if="can('whatsapp.manage')" :href="route('settings.whatsapp.edit')" :active="route().current('settings.whatsapp.*')">
                                        📱 Conexión WhatsApp
                                    </DropdownLink>
                                    <DropdownLink v-if="can('users.manage')" :href="route('admin.users.index')" :active="route().current('admin.users.index')">
                                        👥 Usuarios del Sistema
                                    </DropdownLink>
                                </template>
                            </Dropdown>

                        </div>
                    </div>

                    <!-- Lado Derecho: Usuario -->
                    <div class="flex items-center gap-2">
                    <NotificationBell />
                    <div class="hidden sm:flex sm:items-center">
                        <div class="relative ms-1">
                            <Dropdown align="right" width="48">
                                <template #trigger>
                                    <span class="inline-flex rounded-xl">
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-2 rounded-xl border border-slate-700 bg-slate-800 px-3 py-1.5 text-xs font-bold text-slate-200 hover:text-white transition-all focus:outline-none"
                                        >
                                            <span class="h-6 w-6 rounded-lg bg-emerald-600 text-white flex items-center justify-center text-[11px] font-bold">
                                                {{ $page.props.auth.user.name.charAt(0).toUpperCase() }}
                                            </span>
                                            <span>{{ $page.props.auth.user.name }}</span>
                                            <svg class="h-3.5 w-3.5 opacity-60" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                                <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                            </svg>
                                        </button>
                                    </span>
                                </template>

                                <template #content>
                                    <DropdownLink :href="route('profile.edit')">
                                        👤 Perfil
                                    </DropdownLink>
                                    <DropdownLink
                                        :href="route('logout')"
                                        method="post"
                                        as="button"
                                        class="text-red-600 font-bold"
                                    >
                                        🚪 Cerrar Sesión
                                    </DropdownLink>
                                </template>
                            </Dropdown>
                        </div>
                    </div>

                    <!-- Botón Móvil -->
                    <div class="-me-2 flex items-center sm:hidden">
                        <button
                            @click="showingNavigationDropdown = !showingNavigationDropdown"
                            class="inline-flex items-center justify-center rounded-xl p-2 text-slate-400 hover:bg-slate-800 hover:text-white focus:outline-none transition-colors"
                        >
                            <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                                <path :class="{ hidden: showingNavigationDropdown, 'inline-flex': !showingNavigationDropdown }" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                                <path :class="{ hidden: !showingNavigationDropdown, 'inline-flex': showingNavigationDropdown }" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                    </div>

                </div>
            </div>

            <!-- Desplegable Móvil -->
            <div :class="{ block: showingNavigationDropdown, hidden: !showingNavigationDropdown }" class="sm:hidden border-b border-slate-800 bg-slate-900 px-4 pt-2 pb-6 space-y-3">
                <div class="space-y-1">
                    <ResponsiveNavLink :href="route('dashboard')" :active="route().current('dashboard')" class="!text-slate-200">📊 Dashboard</ResponsiveNavLink>
                    <ResponsiveNavLink v-if="can('chat')" :href="route('chat.index')" :active="route().current('chat.index')" class="!text-slate-200">💬 Chats</ResponsiveNavLink>
                    <ResponsiveNavLink v-if="can('delivery')" :href="route('delivery.index')" :active="route().current('delivery.index')" class="!text-slate-200">🛵 Delivery</ResponsiveNavLink>
                    <ResponsiveNavLink :href="route('internal-chat.index')" :active="route().current('internal-chat.*')" class="!text-slate-200">👥 Equipo</ResponsiveNavLink>
                    <ResponsiveNavLink v-if="can('reports')" :href="route('reports.index')" :active="route().current('reports.index')" class="!text-slate-200">📈 Reportes</ResponsiveNavLink>
                    <ResponsiveNavLink v-if="can('automations.manage')" :href="route('automations.index')" :active="route().current('automations.index')" class="!text-slate-200">⚡ Automatizaciones</ResponsiveNavLink>
                </div>

                <div v-if="can('ai.manage')" class="pt-2 border-t border-slate-800">
                    <div class="px-3 text-[10px] font-extrabold uppercase tracking-wider text-slate-400 mb-1">🤖 Inteligencia Artificial</div>
                    <div class="space-y-1 pl-2">
                        <ResponsiveNavLink v-if="can('ai.manage')" :href="route('ai-settings.index')" :active="route().current('ai-settings.index')" class="!text-slate-300">Configuración IA</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('ai.manage')" :href="route('ai-prompt.edit')" :active="route().current('ai-prompt.edit')" class="!text-slate-300">Prompt y simulador</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('ai.manage')" :href="route('ia-sections.index')" :active="route().current('ia-sections.index')" class="!text-slate-300">Recursos e Información</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('ai.manage')" :href="route('ai-turns.index')" :active="route().current('ai-turns.index')" class="!text-slate-300">Registro de la IA</ResponsiveNavLink>
                    </div>
                </div>

                <ResponsiveNavLink v-if="can('alerts')" :href="route('ai-alerts.index')" :active="route().current('ai-alerts.index')" class="!text-slate-200">🚨 Alertas</ResponsiveNavLink>

                <div v-if="can('tags.manage')" class="pt-2 border-t border-slate-800">
                    <div class="px-3 text-[10px] font-extrabold uppercase tracking-wider text-slate-400 mb-1">🏷️ Etiquetas</div>
                    <div class="space-y-1 pl-2">
                        <ResponsiveNavLink v-if="can('tags.manage')" :href="route('tags.index')" :active="route().current('tags.index')" class="!text-slate-300">Gestionar Etiquetas</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('tags.manage')" :href="route('admin.tag-rules.index')" :active="route().current('admin.tag-rules.index')" class="!text-slate-300">Reglas Tags</ResponsiveNavLink>
                    </div>
                </div>

                <div v-if="hasAny(['products.manage', 'quick-replies.manage', 'files', 'contacts.export', 'users.manage', 'whatsapp.manage', 'payments', 'payments.manage', 'alerts.manage'])" class="pt-2 border-t border-slate-800">
                    <div class="px-3 text-[10px] font-extrabold uppercase tracking-wider text-slate-400 mb-1">📦 Más herramientas</div>
                    <div class="space-y-1 pl-2">
                        <ResponsiveNavLink v-if="can('products.manage')" :href="route('admin.products.index')" :active="route().current('admin.products.index')" class="!text-slate-300">Productos</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('quick-replies.manage')" :href="route('admin.quick-replies.index')" :active="route().current('admin.quick-replies.index')" class="!text-slate-300">Comandos Rápidos</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('files')" :href="route('files.index')" :active="route().current('files.index')" class="!text-slate-300">Archivos</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('contacts.export')" :href="route('admin.exports.index')" :active="route().current('admin.exports.index')" class="!text-slate-300">Exportar Datos</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('payments')" :href="route('payments.index')" :active="route().current('payments.*')" class="!text-slate-300">Pagos</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('payments.manage')" :href="route('settings.culqi.edit')" :active="route().current('settings.culqi.*')" class="!text-slate-300">Pasarela Culqi</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('alerts.manage')" :href="route('settings.alerts.edit')" :active="route().current('settings.alerts.*')" class="!text-slate-300">Reglas de alertas</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('whatsapp.manage')" :href="route('settings.whatsapp.edit')" :active="route().current('settings.whatsapp.*')" class="!text-slate-300">Conexión WhatsApp</ResponsiveNavLink>
                        <ResponsiveNavLink v-if="can('users.manage')" :href="route('admin.users.index')" :active="route().current('admin.users.index')" class="!text-slate-300">Usuarios</ResponsiveNavLink>
                    </div>
                </div>

                <div class="border-t border-slate-800 pt-4">
                    <div class="flex items-center gap-3 px-3 mb-3">
                        <span class="h-8 w-8 rounded-lg bg-emerald-600 text-white flex items-center justify-center font-bold text-xs">
                            {{ $page.props.auth.user.name.charAt(0).toUpperCase() }}
                        </span>
                        <div>
                            <p class="text-xs font-bold text-white">{{ $page.props.auth.user.name }}</p>
                            <p class="text-[11px] text-slate-400 font-mono">{{ $page.props.auth.user.email }}</p>
                        </div>
                    </div>

                    <div class="space-y-1">
                        <ResponsiveNavLink :href="route('profile.edit')" class="!text-slate-300">👤 Mi Perfil</ResponsiveNavLink>
                        <ResponsiveNavLink :href="route('logout')" method="post" as="button" class="text-red-400 font-bold">🚪 Cerrar Sesión</ResponsiveNavLink>
                    </div>
                </div>
            </div>
        </nav>

        <!-- Encabezado de página -->
        <header class="bg-white border-b border-gray-200 shadow-xs" v-if="$slots.header">
            <div class="mx-auto max-w-7xl px-4 py-4 sm:px-6 lg:px-8">
                <slot name="header" />
            </div>
        </header>

        <!-- Contenido -->
        <main>
            <slot />
        </main>
        <FlashBanner />
    </div>
</template>