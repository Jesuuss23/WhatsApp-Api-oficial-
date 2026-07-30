<script setup>
import { ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import { Link } from '@inertiajs/vue3';

const showingNavigationDropdown = ref(false);
</script>

<template>
    <div>
        <div class="min-h-screen bg-gray-100">
            <nav class="border-b border-gray-100 bg-white">
                <!-- Primary Navigation Menu -->
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="flex h-16 justify-between">
                        <div class="flex">
                            <!-- Logo -->
                            <div class="flex shrink-0 items-center">
                                <Link :href="route('dashboard')">
                                    <ApplicationLogo
                                        class="block h-9 w-auto fill-current text-gray-800"
                                    />
                                </Link>
                            </div>

                            <!-- Navigation Links (Desktop) -->
                            <div class="hidden sm:flex sm:items-center sm:space-x-4 text-xs">
                                <!-- Dashboard (siempre visible) -->
                                <NavLink :href="route('dashboard')" :active="route().current('dashboard')">
                                    Dashboard
                                </NavLink>


                                <!-- Separador -->
                                <div class="h-4 w-px bg-gray-200"></div>
                                <NavLink :href="route('automations.index')" :active="route().current('automations.index')">
                                    Automatizaciones
                                </NavLink>
                                <!-- 💬 Conversaciones (dropdown) -->
                                <Dropdown align="left" width="48">
                                    <template #trigger>
                                        <button class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none">
                                            💬 Conversaciones
                                            <svg class="-me-0.5 ms-2 h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                                <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                            </svg>
                                        </button>
                                    </template>
                                    <template #content>
                                        <DropdownLink :href="route('chat.index')" :active="route().current('chat.index')">
                                            Chats
                                        </DropdownLink>
                                        <DropdownLink :href="route('internal-chat.index')" :active="route().current('internal-chat.index')">
                                            Chats Internos
                                        </DropdownLink>
                                    </template>
                                </Dropdown>

                                <!-- Separador -->
                                <div class="h-4 w-px bg-gray-200"></div>

                                <!-- Grupos solo para NO repartidores -->
                                <template v-if="$page.props.auth.rol !== 'Repartidor'">
                                    <!-- 🤖 Inteligencia Artificial (dropdown) -->
                                    <Dropdown align="left" width="48">
                                        <template #trigger>
                                            <button class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none">
                                                🤖 Inteligencia Artificial
                                                <svg class="-me-0.5 ms-2 h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                                </svg>
                                            </button>
                                        </template>
                                        <template #content>
                                            <DropdownLink :href="route('ai-settings.index')" :active="route().current('ai-settings.index')">
                                                Config IA
                                            </DropdownLink>
                                            <DropdownLink :href="route('ia-sections.index')" :active="route().current('ia-sections.index')">
                                                Recursos IA
                                            </DropdownLink>
                                            <DropdownLink :href="route('ai-alerts.index')" :active="route().current('ai-alerts.index')">
                                                Alertas
                                            </DropdownLink>
                                        </template>
                                    </Dropdown>

                                    <!-- Separador -->
                                    <div class="h-4 w-px bg-gray-200"></div>

                                    <!-- 📊 Gestión (dropdown) -->
                                    <Dropdown align="left" width="48">
                                        <template #trigger>
                                            <button class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none">
                                                📊 Gestión
                                                <svg class="-me-0.5 ms-2 h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                                </svg>
                                            </button>
                                        </template>
                                        <template #content>
                                            <DropdownLink :href="route('reports.index')" :active="route().current('reports.index')">
                                                Reportes
                                            </DropdownLink>
                                            <DropdownLink :href="route('tags.index')" :active="route().current('tags.index')">
                                                Etiquetas
                                            </DropdownLink>
                                            <DropdownLink :href="route('files.index')" :active="route().current('files.index')">
                                                Archivos
                                            </DropdownLink>
                                            <DropdownLink :href="route('admin.exports.index')" :active="route().current('admin.exports.index')">
                                                Exportar
                                            </DropdownLink>
                                        </template>
                                    </Dropdown>

                                    <!-- Separador -->
                                    <div class="h-4 w-px bg-gray-200"></div>

                                    <!-- ⚙️ Administración (dropdown) -->
                                    <Dropdown align="left" width="48">
                                        <template #trigger>
                                            <button class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none">
                                                ⚙️ Administración
                                                <svg class="-me-0.5 ms-2 h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                                </svg>
                                            </button>
                                        </template>
                                        <template #content>
                                            <DropdownLink :href="route('admin.quick-replies.index')" :active="route().current('admin.quick-replies.index')">
                                                Comandos
                                            </DropdownLink>
                                            <DropdownLink :href="route('admin.tag-rules.index')" :active="route().current('admin.tag-rules.index')">
                                                Reglas Tags
                                            </DropdownLink>
                                            <DropdownLink :href="route('admin.users.index')" :active="route().current('admin.users.index')">
                                                Usuarios
                                            </DropdownLink>
                                        </template>
                                    </Dropdown>

                                    <!-- Separador -->
                                    <div class="h-4 w-px bg-gray-200"></div>
                                </template>
                                <!-- 🛍️ Productos (dropdown) -->
                                <Dropdown align="left" width="48">
                                    <template #trigger>
                                        <button class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none">
                                            🛍️ Productos
                                            <svg class="-me-0.5 ms-2 h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                                <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                            </svg>
                                        </button>
                                    </template>
                                    <template #content>
                                        <DropdownLink :href="route('admin.products.index')" :active="route().current('admin.products.index')">
                                            Productos
                                        </DropdownLink>
                                    </template>
                                </Dropdown>

                                <!-- 🚚 Repartos (dropdown) -->
                                <Dropdown align="left" width="48">
                                    <template #trigger>
                                        <button class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none">
                                            🚚 Repartos
                                            <svg class="-me-0.5 ms-2 h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                                <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                            </svg>
                                        </button>
                                    </template>
                                    <template #content>
                                        <DropdownLink :href="route('delivery.index')" :active="route().current('delivery.index')">
                                            Repartos
                                        </DropdownLink>
                                    </template>
                                </Dropdown>
                            </div>
                        </div>

                        <div class="hidden sm:ms-6 sm:flex sm:items-center">
                            <!-- Settings Dropdown -->
                            <div class="relative ms-3">
                                <Dropdown align="right" width="48">
                                    <template #trigger>
                                        <span class="inline-flex rounded-md">
                                            <button
                                                type="button"
                                                class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none"
                                            >
                                                {{ $page.props.auth.user.name }}

                                                <svg
                                                    class="-me-0.5 ms-2 h-4 w-4"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    viewBox="0 0 20 20"
                                                    fill="currentColor"
                                                >
                                                    <path
                                                        fill-rule="evenodd"
                                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                        clip-rule="evenodd"
                                                    />
                                                </svg>
                                            </button>
                                        </span>
                                    </template>

                                    <template #content>
                                        <DropdownLink
                                            :href="route('profile.edit')"
                                        >
                                            Profile
                                        </DropdownLink>
                                        <DropdownLink
                                            :href="route('logout')"
                                            method="post"
                                            as="button"
                                        >
                                            Log Out
                                        </DropdownLink>
                                    </template>
                                </Dropdown>
                            </div>
                        </div>

                        <!-- Hamburger -->
                        <div class="-me-2 flex items-center sm:hidden">
                            <button
                                @click="
                                    showingNavigationDropdown =
                                        !showingNavigationDropdown
                                "
                                class="inline-flex items-center justify-center rounded-md p-2 text-gray-400 transition duration-150 ease-in-out hover:bg-gray-100 hover:text-gray-500 focus:bg-gray-100 focus:text-gray-500 focus:outline-none"
                            >
                                <svg
                                    class="h-6 w-6"
                                    stroke="currentColor"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        :class="{
                                            hidden: showingNavigationDropdown,
                                            'inline-flex':
                                                !showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M4 6h16M4 12h16M4 18h16"
                                    />
                                    <path
                                        :class="{
                                            hidden: !showingNavigationDropdown,
                                            'inline-flex':
                                                showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Responsive Navigation Menu (Móviles) -->
                <div
                    :class="{
                        block: showingNavigationDropdown,
                        hidden: !showingNavigationDropdown,
                    }"
                    class="sm:hidden"
                >
                    <div class="space-y-1 pb-3 pt-2">
                        <!-- Dashboard (siempre visible) -->
                        <ResponsiveNavLink :href="route('dashboard')" :active="route().current('dashboard')">
                            Dashboard
                        </ResponsiveNavLink>

                        <!-- 💬 Conversaciones -->
                        <div class="mt-2">
                            <div class="px-3 text-xs font-semibold uppercase tracking-wider text-gray-400">
                                💬 Conversaciones
                            </div>
                            <div class="ml-4 space-y-1">
                                <ResponsiveNavLink :href="route('chat.index')" :active="route().current('chat.index')">
                                    Chats
                                </ResponsiveNavLink>
                                <ResponsiveNavLink :href="route('internal-chat.index')" :active="route().current('internal-chat.index')">
                                    Chats Internos
                                </ResponsiveNavLink>
                            </div>
                        </div>

                        <!-- Grupos solo para NO repartidores -->
                        <template v-if="$page.props.auth.rol !== 'Repartidor'">
                            <!-- 🤖 Inteligencia Artificial -->
                            <div class="mt-2">
                                <div class="px-3 text-xs font-semibold uppercase tracking-wider text-gray-400">
                                    🤖 Inteligencia Artificial
                                </div>
                                <div class="ml-4 space-y-1">
                                    <ResponsiveNavLink :href="route('ai-settings.index')" :active="route().current('ai-settings.index')">
                                        Config IA
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink :href="route('ai-alerts.index')" :active="route().current('ai-alerts.index')">
                                        Alertas
                                    </ResponsiveNavLink>
                                </div>
                            </div>

                            <!-- 📊 Gestión -->
                            <div class="mt-2">
                                <div class="px-3 text-xs font-semibold uppercase tracking-wider text-gray-400">
                                    📊 Gestión
                                </div>
                                <div class="ml-4 space-y-1">
                                    <ResponsiveNavLink :href="route('reports.index')" :active="route().current('reports.index')">
                                        Reportes
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink :href="route('tags.index')" :active="route().current('tags.index')">
                                        Etiquetas
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink :href="route('files.index')" :active="route().current('files.index')">
                                        Archivos
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink :href="route('admin.exports.index')" :active="route().current('admin.exports.index')">
                                        Exportar
                                    </ResponsiveNavLink>
                                </div>
                            </div>

                            <!-- ⚙️ Administración -->
                            <div class="mt-2">
                                <div class="px-3 text-xs font-semibold uppercase tracking-wider text-gray-400">
                                    ⚙️ Administración
                                </div>
                                <div class="ml-4 space-y-1">
                                    <ResponsiveNavLink :href="route('admin.quick-replies.index')" :active="route().current('admin.quick-replies.index')">
                                        Comandos
                                    </ResponsiveNavLink>
                                    <ResponsiveNavLink :href="route('admin.tag-rules.index')" :active="route().current('admin.tag-rules.index')">
                                        Reglas Tags
                                    </ResponsiveNavLink>
                                </div>
                            </div>
                        </template>
                        <!-- 🛍️ Productos -->
                        <div class="mt-2">
                            <div class="px-3 text-xs font-semibold uppercase tracking-wider text-gray-400">
                                🛍️ Productos
                            </div>
                            <div class="ml-4 space-y-1">
                                <ResponsiveNavLink :href="route('admin.products.index')" :active="route().current('admin.products.index')">
                                    Productos
                                </ResponsiveNavLink>
                            </div>
                        </div>
                        <!-- 🚚 Repartos (siempre visible) -->
                        <div class="mt-2">
                            <div class="px-3 text-xs font-semibold uppercase tracking-wider text-gray-400">
                                🚚 Repartos
                            </div>
                            <div class="ml-4 space-y-1">
                                <ResponsiveNavLink :href="route('delivery.index')" :active="route().current('delivery.index')">
                                    Repartos
                                </ResponsiveNavLink>
                            </div>
                        </div>
                    </div>

                    <!-- Responsive Settings Options -->
                    <div class="border-t border-gray-200 pb-1 pt-4">
                        <div class="px-4">
                            <div class="text-base font-medium text-gray-800">
                                {{ $page.props.auth.user.name }}
                            </div>
                            <div class="text-sm font-medium text-gray-500">
                                {{ $page.props.auth.user.email }}
                            </div>
                        </div>

                        <div class="mt-3 space-y-1">
                            <ResponsiveNavLink :href="route('profile.edit')">
                                Profile
                            </ResponsiveNavLink>
                            <ResponsiveNavLink
                                :href="route('logout')"
                                method="post"
                                as="button"
                            >
                                Log Out
                            </ResponsiveNavLink>
                        </div>
                    </div>
                </div>
            </nav>

            <!-- Page Heading -->
            <header
                class="bg-white shadow"
                v-if="$slots.header"
            >
                <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
                    <slot name="header" />
                </div>
            </header>

            <!-- Page Content -->
            <main>
                <slot />
            </main>
        </div>
    </div>
</template>