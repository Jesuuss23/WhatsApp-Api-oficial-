<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useAbilities } from '@/composables/useAbilities';

const { can } = useAbilities();

// Módulos del sistema basados en la navegación
const modules = [
    {
        title: 'Gestión de Chats',
        desc: 'Atención multicanal de clientes por WhatsApp, respuestas rápidas y control de conversaciones.',
        icon: '💬',
        route: 'chat.index',
        ability: 'chat',
    },
    {
        title: 'Centro de Alertas e Insights',
        desc: 'Validación en tiempo real de comprobantes Yape/Plin, gestión de reclamos y oportunidades de cierre.',
        icon: '🚨',
        route: 'ai-alerts.index',
        ability: 'alerts',
    },
    {
        title: 'Automatizaciones & Secuencias',
        desc: 'Configura flujos automáticos de mensajes, seguimiento continuo y detonadores por etiquetas.',
        icon: '⚡',
        route: 'automations.index',
        ability: 'automations.manage',
    },
    {
        title: 'Configuración de Inteligencia Artificial',
        desc: 'Personaliza los prompts, reglas del bot, métodos de pago activos y zonas de delivery.',
        icon: '🤖',
        route: 'ai-settings.index',
        ability: 'ai.manage',
    },
    {
        title: 'Catálogos y Material de Ventas',
        desc: 'Administra PDFs, imágenes comerciales y listas de productos que la IA enviará a los clientes.',
        icon: '📚',
        route: 'ia-sections.index',
        ability: 'ai.manage',
    },
    {
        title: 'Etiquetas y Reglas',
        desc: 'Segmentación de clientes por comportamiento y reglas de asignación automática de etiquetas.',
        icon: '🏷️',
        route: 'tags.index',
        ability: 'tags.manage',
    },
    {
        title: 'Catálogo de Productos',
        desc: 'Lista de precios unitarios por kilo o unidad para cotizaciones automáticas en el chat.',
        icon: '📦',
        route: 'admin.products.index',
        ability: 'products.manage',
    },
    {
        title: 'Comandos Rápidos',
        desc: 'Respuestas predeterminadas y atajos de teclado para acelerar la atención de los asesores.',
        icon: '⌨️',
        route: 'admin.quick-replies.index',
        ability: 'quick-replies.manage',
    },
    {
        title: 'Gestión de Usuarios',
        desc: 'Administración de cuentas para asesores, supervisores y permisos dentro de la plataforma.',
        icon: '👥',
        route: 'admin.users.index',
        ability: 'users.manage',
    },
];

const visibleModules = computed(() => modules.filter((module) => can(module.ability)));
</script>

<template>
    <Head title="Dashboard" />

    <AuthenticatedLayout>
        <div class="py-6 sm:py-8 bg-neutral-900/5 min-h-screen">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 space-y-6">
                
                <!-- Encabezado Principal con Rojo de Marca -->
                <div class="bg-gradient-to-r from-red-600 to-red-700 p-6 rounded-2xl shadow-md text-white flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-xl sm:text-2xl font-black tracking-tight flex items-center gap-2">
                            <span>👋</span> Panel de Control — {{ $page.props.appName }}
                        </h1>
                        <p class="text-xs sm:text-sm text-red-100 mt-1">
                            Selecciona un módulo del sistema para comenzar a operar.
                        </p>
                    </div>

                    <div class="flex items-center gap-2 self-start sm:self-auto">
                        <span class="inline-flex items-center px-3 py-1 rounded-xl text-xs font-bold bg-white/10 text-white border border-white/20 backdrop-blur-xs gap-1.5">
                            <span class="h-2 w-2 rounded-full bg-emerald-400 animate-pulse"></span>
                            <span>Sistema Activo</span>
                        </span>
                    </div>
                </div>

                <!-- Grilla de Módulos (Estilo Tarjetas Rojas) -->
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-5">
                    <Link
                        v-for="module in visibleModules"
                        :key="module.title"
                        :href="route(module.route)"
                        class="group bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs hover:shadow-md hover:border-red-200 transition-all duration-200 flex flex-col justify-between space-y-3 relative overflow-hidden"
                    >
                        <div class="flex items-center justify-between">
                            <div class="w-12 h-12 rounded-xl bg-red-50 text-red-600 flex items-center justify-center text-2xl group-hover:bg-red-600 group-hover:text-white transition-colors duration-200 shadow-2xs">
                                {{ module.icon }}
                            </div>
                            <span class="text-red-500 font-bold text-xs opacity-0 group-hover:opacity-100 group-hover:translate-x-1 transition-all">
                                Ingresar &rarr;
                            </span>
                        </div>

                        <div>
                            <h3 class="font-bold text-gray-900 text-sm group-hover:text-red-600 transition-colors">
                                {{ module.title }}
                            </h3>
                            <p class="text-xs text-gray-500 mt-1 leading-relaxed">
                                {{ module.desc }}
                            </p>
                        </div>
                    </Link>
                </div>

            </div>
        </div>
    </AuthenticatedLayout>
</template>