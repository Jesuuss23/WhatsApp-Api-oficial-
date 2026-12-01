<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import axios from 'axios';
import { CheckCircle2, Clock, Lock, AlertTriangle, Loader2 } from 'lucide-vue-next';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import { UiAlert, UiBadge, UiButton, UiField, UiInput } from '@/Components/ui';
import { money } from '@/lib/format';

const props = defineProps({
    state: String,
    token: String,
    business: String,
    order: Object,
    expires_at: String,
    paid_at: String,
    email: String,
    checkout: Object,
});

const status = ref(props.state);
const email = ref(props.email || '');
const busy = ref(false);
const error = ref(null);
const waitingOrder = ref(false);
let culqi = null;
let pollTimer = null;


const qty = (i) => (i.unidad === 'kilo' ? `${i.cantidad} kg` : `${i.cantidad} x`);

const messages = {
    paid: ['¡Pago recibido!', 'Tu pedido quedó confirmado. Te escribiremos por WhatsApp con los detalles del envío.'],
    expired: ['Este link venció', 'Pídenos uno nuevo por WhatsApp y te lo enviamos al momento.'],
    cancelled: ['Este link ya no es válido', 'Se generó un link más reciente para tu pedido. Revisa el último que te enviamos por WhatsApp.'],
    closed: ['Este pedido ya no está pendiente de pago', 'Si tienes dudas, escríbenos por WhatsApp.'],
    unavailable: ['El pago en línea no está disponible', 'Por favor escríbenos por WhatsApp para coordinar otro medio de pago.'],
};

const notice = computed(() => messages[status.value] || null);

function route(name) {
    const base = `/pagar/${props.token}`;
    return { prepare: `${base}/preparar`, charge: `${base}/cobrar`, check: `${base}/verificar` }[name];
}

function loadScript() {
    return new Promise((resolve, reject) => {
        if (window.CulqiCheckout) return resolve();
        const s = document.createElement('script');
        s.src = 'https://js.culqi.com/checkout-js';
        s.onload = resolve;
        s.onerror = () => reject(new Error('No se pudo cargar la pasarela de pago.'));
        document.head.appendChild(s);
    });
}

async function pay() {
    error.value = null;
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email.value)) {
        error.value = 'Ingresa un correo válido para enviarte la constancia.';
        return;
    }

    busy.value = true;
    try {
        const { data } = await axios.post(route('prepare'), { email: email.value });
        await loadScript();

        const methods = props.checkout.methods;
        const config = {
            settings: {
                title: props.business,
                currency: props.checkout.currency,
                amount: props.checkout.amount,
                ...(data.order_id ? { order: data.order_id } : {}),
            },
            client: { email: email.value },
            options: {
                lang: 'auto',
                installments: false,
                modal: true,
                paymentMethods: methods,
                paymentMethodsSort: Object.keys(methods).filter((k) => methods[k]),
            },
            appearance: { theme: 'default', menuType: 'sidebar' },
        };

        culqi = new window.CulqiCheckout(props.checkout.public_key, config);
        culqi.culqi = onCulqi;
        culqi.open();
    } catch (e) {
        error.value = e.response?.data?.message || e.message || 'No se pudo iniciar el pago.';
    } finally {
        busy.value = false;
    }
}

async function onCulqi() {
    if (culqi?.token) {
        const tokenId = culqi.token.id;
        culqi.close?.();
        busy.value = true;
        try {
            await axios.post(route('charge'), { token_id: tokenId, email: culqi.token.email || email.value });
            status.value = 'paid';
        } catch (e) {
            error.value = e.response?.data?.message || 'El pago no fue aprobado. Intenta con otro medio.';
        } finally {
            busy.value = false;
        }
    } else if (culqi?.order) {
        // Yape, billetera o PagoEfectivo: la confirmación llega desde Culqi.
        culqi.close?.();
        waitingOrder.value = true;
        poll();
    } else if (culqi?.error) {
        error.value = culqi.error.user_message || culqi.error.merchant_message || 'Ocurrió un error con el pago.';
    }
}

function poll(attempt = 0) {
    clearTimeout(pollTimer);
    axios.post(route('check')).then(({ data }) => {
        if (data.paid) {
            status.value = 'paid';
            waitingOrder.value = false;
        } else if (attempt < 120) {
            pollTimer = setTimeout(() => poll(attempt + 1), 5000);
        }
    }).catch(() => {
        if (attempt < 120) pollTimer = setTimeout(() => poll(attempt + 1), 8000);
    });
}

onBeforeUnmount(() => clearTimeout(pollTimer));
</script>

<template>
    <Head :title="`Pagar pedido #${order.id}`" />
    <div class="flex min-h-screen items-start justify-center bg-canvas px-4 py-8 sm:items-center">
        <div class="w-full max-w-md">
            <div class="mb-4 flex items-center justify-center gap-2 text-fg">
                <ApplicationLogo class="h-7 w-7" />
                <span class="font-semibold">{{ business }}</span>
            </div>

            <div class="overflow-hidden rounded-2xl border border-line bg-surface shadow-card">
                <div class="flex items-start justify-between gap-3 border-b border-line px-6 py-5">
                    <div>
                        <h1 class="text-lg font-semibold text-fg">Pedido #{{ order.id }}</h1>
                        <p class="text-sm text-fg-subtle">{{ order.client_name }}</p>
                    </div>
                    <UiBadge v-if="checkout?.test_mode" tone="warning">Modo prueba</UiBadge>
                </div>

                <div class="space-y-2 px-6 py-5 text-sm">
                    <div v-for="(item, i) in order.items" :key="i" class="flex justify-between gap-3">
                        <span class="text-fg-muted">{{ qty(item) }} {{ item.nombre }}</span>
                        <span class="shrink-0 font-medium tabular-nums text-fg">{{ money(item.total) }}</span>
                    </div>
                    <p v-if="order.details" class="whitespace-pre-line text-fg-muted">{{ order.details }}</p>

                    <div class="mt-2 space-y-1 border-t border-dashed border-line pt-2 text-fg-muted">
                        <div class="flex justify-between"><span>Subtotal</span><span class="tabular-nums">{{ money(order.subtotal) }}</span></div>
                        <div class="flex justify-between"><span>Delivery</span><span class="tabular-nums">{{ order.delivery ? money(order.delivery) : 'Gratis' }}</span></div>
                    </div>
                    <div class="flex items-baseline justify-between pt-1">
                        <span class="font-semibold text-fg">Total</span>
                        <span class="text-2xl font-semibold tabular-nums text-fg">{{ money(order.total) }}</span>
                    </div>
                </div>

                <div class="border-t border-line bg-subtle/40 px-6 py-5">
                    <div v-if="notice" class="flex flex-col items-center gap-2 py-2 text-center">
                        <component :is="status === 'paid' ? CheckCircle2 : status === 'expired' ? Clock : AlertTriangle" :class="['h-10 w-10', status === 'paid' ? 'text-success' : 'text-warning']" />
                        <p class="font-semibold text-fg">{{ notice[0] }}</p>
                        <p class="text-sm text-fg-muted">{{ notice[1] }}</p>
                        <p v-if="status === 'paid' && paid_at" class="text-xs text-fg-subtle">Pagado el {{ paid_at }}</p>
                    </div>

                    <div v-else class="space-y-4">
                        <UiAlert v-if="waitingOrder" tone="info" title="Esperando la confirmación de tu pago…">
                            <span class="inline-flex items-center gap-1"><Loader2 class="h-3.5 w-3.5 animate-spin" /> Si pagaste con un código (PagoEfectivo), se confirmará cuando completes el pago. Puedes cerrar esta página.</span>
                        </UiAlert>

                        <UiField label="Correo para tu constancia" :error="error">
                            <UiInput v-model="email" type="email" autocomplete="email" inputmode="email" placeholder="tucorreo@ejemplo.com" :error="!!error" />
                        </UiField>

                        <UiButton variant="primary" size="lg" block :loading="busy" @click="pay">Pagar {{ money(order.total) }}</UiButton>

                        <p class="flex items-center justify-center gap-1 text-center text-xs text-fg-subtle">
                            <Lock class="h-3 w-3" /> Pago seguro procesado por Culqi · vence el {{ expires_at }}
                        </p>
                        <p v-if="checkout?.test_mode" class="text-center text-xs font-medium text-warning">Modo de prueba: no se cobrará dinero real.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
