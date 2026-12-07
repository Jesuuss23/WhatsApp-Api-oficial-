<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { CheckCircle2, CircleSlash, Clock, MapPin, PackageCheck, Truck } from 'lucide-vue-next';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import { money } from '@/lib/format';

/** Seguimiento del pedido para el cliente: estado y rango de llegada. */
const props = defineProps({
    business: String,
    expired: Boolean,
    order: Object,
});

const steps = [
    { key: 'confirmado', label: 'Pedido confirmado', icon: CheckCircle2 },
    { key: 'en_ruta', label: 'En camino', icon: Truck },
    { key: 'llego', label: 'El repartidor llegó', icon: MapPin },
    { key: 'entregado', label: 'Entregado', icon: PackageCheck },
];
const index = computed(() => steps.findIndex((s) => s.key === props.order?.step));
const ended = computed(() => ['entregado', 'no_entregado', 'cancelado'].includes(props.order?.step));

// Mientras el pedido está en curso, la página se actualiza sola cada minuto.
let timer = null;
onMounted(() => {
    if (!props.expired && !ended.value) timer = setInterval(() => router.reload({ preserveScroll: true }), 60000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <Head :title="`Pedido #${order.id}`" />
    <div class="flex min-h-screen items-start justify-center bg-canvas px-4 py-8 sm:items-center">
        <div class="w-full max-w-md">
            <div class="mb-4 flex items-center justify-center gap-2 text-fg">
                <ApplicationLogo class="h-7 w-7" />
                <span class="font-semibold">{{ business }}</span>
            </div>

            <div class="overflow-hidden rounded-2xl border border-line bg-surface shadow-card">
                <div class="border-b border-line px-6 py-5">
                    <h1 class="text-lg font-semibold text-fg">Pedido #{{ order.id }}</h1>
                    <p v-if="!expired && order.client" class="text-sm text-fg-subtle">Hola, {{ order.client }}</p>
                </div>

                <div v-if="expired" class="flex flex-col items-center gap-2 px-6 py-10 text-center">
                    <Clock class="h-10 w-10 text-fg-subtle" />
                    <p class="font-semibold text-fg">Este enlace ya venció</p>
                    <p class="text-sm text-fg-muted">Si tienes dudas sobre tu pedido, escríbenos por WhatsApp.</p>
                </div>

                <template v-else>
                    <!-- Resumen del momento -->
                    <div class="px-6 py-5">
                        <div v-if="order.step === 'en_ruta'" class="rounded-xl bg-primary-soft/60 p-4 text-center">
                            <p class="text-sm text-fg-muted">{{ order.courier ? `${order.courier} va en camino` : 'Tu pedido va en camino' }}</p>
                            <p v-if="order.eta" class="mt-1 text-2xl font-semibold tabular-nums text-fg">{{ order.eta.from }} – {{ order.eta.to }}</p>
                            <p v-if="order.eta" class="text-xs text-fg-subtle">Llegada estimada (hora de Lima). Puede variar por el tráfico.</p>
                            <p v-else-if="order.window" class="mt-1 text-lg font-semibold text-fg">Entre {{ order.window }}</p>
                        </div>
                        <div v-else-if="order.step === 'llego'" class="rounded-xl bg-success-soft p-4 text-center">
                            <p class="font-semibold text-fg">El repartidor llegó a tu dirección</p>
                            <p class="text-sm text-fg-muted">a las {{ order.arrived_at }}</p>
                        </div>
                        <div v-else-if="order.step === 'entregado'" class="rounded-xl bg-success-soft p-4 text-center">
                            <p class="font-semibold text-fg">¡Pedido entregado!</p>
                            <p v-if="order.delivered_at" class="text-sm text-fg-muted">{{ order.delivered_at }} · Gracias por tu compra</p>
                        </div>
                        <div v-else-if="order.step === 'no_entregado'" class="rounded-xl bg-warning-soft p-4 text-center">
                            <CircleSlash class="mx-auto mb-1 h-6 w-6 text-warning" />
                            <p class="font-semibold text-fg">Hoy no pudimos entregar tu pedido</p>
                            <p v-if="order.failure" class="text-sm text-fg-muted">{{ order.failure }}. Te escribiremos para coordinar otra entrega.</p>
                        </div>
                        <div v-else-if="order.step === 'cancelado'" class="rounded-xl bg-subtle p-4 text-center">
                            <p class="font-semibold text-fg">Este pedido fue cancelado</p>
                        </div>
                        <div v-else class="rounded-xl bg-subtle p-4 text-center">
                            <p class="font-semibold text-fg">Tu pedido está confirmado</p>
                            <p class="text-sm text-fg-muted">
                                <template v-if="order.date">Sale a reparto el {{ order.date }}<template v-if="order.window">, entre {{ order.window }}</template>.</template>
                                <template v-else>Te avisaremos cuando salga a reparto.</template>
                            </p>
                        </div>
                    </div>

                    <!-- Pasos -->
                    <ol v-if="!['no_entregado', 'cancelado'].includes(order.step)" class="space-y-3 border-t border-line px-6 py-5">
                        <li v-for="(s, i) in steps" :key="s.key" class="flex items-center gap-3 text-sm">
                            <span :class="['flex h-8 w-8 shrink-0 items-center justify-center rounded-full', i <= index ? 'bg-primary text-primary-fg' : 'bg-subtle text-fg-subtle']">
                                <component :is="s.icon" class="h-4 w-4" />
                            </span>
                            <span :class="i <= index ? 'font-medium text-fg' : 'text-fg-subtle'">{{ s.label }}</span>
                        </li>
                    </ol>

                    <div v-if="order.pays_on_delivery && !ended" class="border-t border-line bg-subtle/40 px-6 py-4 text-center text-sm text-fg-muted">
                        Ten a la mano <span class="font-semibold text-fg">{{ money(order.total) }}</span> para pagar al recibir.
                    </div>
                </template>
            </div>
        </div>
    </div>
</template>
