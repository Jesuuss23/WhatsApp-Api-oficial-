<script setup>
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    canLogin: {
        type: Boolean,
    },
    canRegister: {
        type: Boolean,
    },
    laravelVersion: {
        type: String,
        required: true,
    },
    phpVersion: {
        type: String,
        required: true,
    },
});
</script>

<template>
    <Head title="Bienvenido - Agropecuaria Don Guando" />

    <div class="min-h-screen bg-neutral-950 text-white flex flex-col justify-between selection:bg-emerald-500 selection:text-white relative overflow-hidden">
        
        <!-- Efectos de Fondo Luminoso -->
        <div class="absolute -top-40 -left-40 w-96 h-96 bg-emerald-600/20 rounded-full blur-3xl pointer-events-none"></div>
        <div class="absolute top-1/2 -right-40 w-96 h-96 bg-indigo-600/15 rounded-full blur-3xl pointer-events-none"></div>

        <!-- Encabezado y Navegación -->
        <header class="relative z-10 max-w-7xl w-full mx-auto px-6 py-6 flex items-center justify-between">
            <div class="flex items-center space-x-2">
                <span class="inline-block h-2.5 w-2.5 rounded-full bg-emerald-500 animate-pulse"></span>
                <span class="text-xs font-mono tracking-widest text-neutral-400 uppercase">Sistema Operativo</span>
            </div>

            <!-- Botones de Autenticación -->
            <nav v-if="canLogin" class="flex items-center space-x-3">
                <Link
                    v-if="$page.props.auth.user"
                    :href="route('dashboard')"
                    class="bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs px-5 py-2.5 rounded-xl transition-all shadow-lg shadow-emerald-950/50"
                >
                    Ir al Dashboard &rarr;
                </Link>

                <template v-else>
                    <Link
                        :href="route('login')"
                        class="bg-neutral-800 hover:bg-neutral-700 text-neutral-200 hover:text-white font-semibold text-xs px-4 py-2.5 rounded-xl border border-neutral-700/80 transition-all"
                    >
                        Iniciar Sesión
                    </Link>

                    <Link
                        v-if="canRegister"
                        :href="route('register')"
                        class="bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs px-4 py-2.5 rounded-xl transition-all shadow-lg shadow-emerald-950/50"
                    >
                        Registrarse
                    </Link>
                </template>
            </nav>
        </header>

        <!-- Contenido Central Hero -->
        <main class="relative z-10 max-w-5xl w-full mx-auto px-6 py-12 flex flex-col items-center text-center my-auto">
            
            <!-- Logo Don Guando Blanco -->
            <div class="mb-6 relative group">
                <div class="absolute -inset-1 bg-gradient-to-r from-emerald-500 to-indigo-500 rounded-2xl blur-lg opacity-30 group-hover:opacity-60 transition duration-500"></div>
                <img
                    src="/storage/logo-don-guando-blanco.png"
                    alt="Agropecuaria Don Guando Logo"
                    class="relative h-20 sm:h-28 w-auto object-contain mx-auto drop-shadow-2xl"
                    @error="$event.target.src = '/storage/uploads/2021/08/logo-don-guando-blanco.png'"
                />
            </div>

            <h1 class="text-2xl sm:text-4xl font-extrabold text-white tracking-tight max-w-2xl leading-tight">
                Plataforma Integral de Gestión Comercial & Automatización IA
            </h1>
            <p class="text-neutral-400 text-xs sm:text-sm max-w-xl mt-3 leading-relaxed">
                Atención multiagente por WhatsApp, secuencias automáticas, validación de comprobantes Yape/Plin y gestión de pedidos.
            </p>

            <!-- Acciones Rápidas Principal -->
            <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                <Link
                    v-if="$page.props.auth.user"
                    :href="route('chat.index')"
                    class="bg-emerald-600 hover:bg-emerald-500 active:bg-emerald-700 text-white font-bold text-xs px-6 py-3 rounded-xl transition-all shadow-lg shadow-emerald-950/80 flex items-center gap-2"
                >
                    <span>💬</span>
                    <span>Abrir Chat Multicanal</span>
                </Link>
                <Link
                    v-else
                    :href="route('login')"
                    class="bg-emerald-600 hover:bg-emerald-500 active:bg-emerald-700 text-white font-bold text-xs px-6 py-3 rounded-xl transition-all shadow-lg shadow-emerald-950/80 flex items-center gap-2"
                >
                    <span>🔐</span>
                    <span>Ingresar al Sistema</span>
                </Link>
            </div>

            <!-- Grilla de Módulos Destacados -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 w-full mt-14 text-left">
                <div class="bg-neutral-900/80 border border-neutral-800 p-5 rounded-2xl shadow-xl backdrop-blur-xs">
                    <span class="text-2xl">🤖</span>
                    <h3 class="font-bold text-neutral-200 text-sm mt-3">Agente de IA</h3>
                    <p class="text-neutral-500 text-xs mt-1 leading-relaxed">Respuestas automáticas, transcripción de audios.</p>
                </div>

                <div class="bg-neutral-900/80 border border-neutral-800 p-5 rounded-2xl shadow-xl backdrop-blur-xs">
                    <span class="text-2xl">⚡</span>
                    <h3 class="font-bold text-neutral-200 text-sm mt-3">Secuencias & Flujos</h3>
                    <p class="text-neutral-500 text-xs mt-1 leading-relaxed">Automatizaciones de seguimiento constante activadas por etiquetas de clientes.</p>
                </div>

                <div class="bg-neutral-900/80 border border-neutral-800 p-5 rounded-2xl shadow-xl backdrop-blur-xs">
                    <span class="text-2xl">🛍️</span>
                    <h3 class="font-bold text-neutral-200 text-sm mt-3">Gestión de Pedidos</h3>
                    <p class="text-neutral-500 text-xs mt-1 leading-relaxed">Cotización rápida, zonas de delivery.</p>
                </div>
            </div>

        </main>

        <!-- Pie de página -->
        <footer class="relative z-10 max-w-7xl w-full mx-auto px-6 py-6 text-center text-xs text-neutral-600 border-t border-neutral-900 flex flex-col sm:flex-row justify-between items-center gap-2">
            <p>© {{ new Date().getFullYear() }} Agropecuaria Don Guando. Todos los derechos reservados.</p>
            <p class="font-mono text-[11px] text-neutral-700">Powered by Laravel v{{ laravelVersion }} (PHP v{{ phpVersion }})</p>
        </footer>

    </div>
</template>