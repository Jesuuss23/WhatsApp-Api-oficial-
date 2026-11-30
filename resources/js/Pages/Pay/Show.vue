<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import axios from 'axios';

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

const money = (n) => 'S/ ' + Number(n || 0).toFixed(2);
const qty = (i) => (i.unidad === 'kilo' ? `${i.cantidad} kg` : `${i.cantidad} x`);

const messages = {
    paid: ['✅ ¡Pago recibido!', 'Tu pedido quedó confirmado. Te escribiremos por WhatsApp con los detalles del envío.'],
    expired: ['⏰ Este link venció', 'Pídenos uno nuevo por WhatsApp y te lo enviamos al momento.'],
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
    <div class="min-h-screen bg-slate-100 flex items-start sm:items-center justify-center px-4 py-8">
        <div class="w-full max-w-md bg-white rounded-3xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="bg-slate-900 text-white px-6 py-5">
                <p class="text-xs uppercase tracking-wider text-slate-400">{{ business }}</p>
                <h1 class="text-lg font-bold mt-0.5">Pedido #{{ order.id }}</h1>
                <p class="text-sm text-slate-300">{{ order.client_name }}</p>
            </div>

            <div class="px-6 py-5 space-y-2 text-sm">
                <div v-for="(item, i) in order.items" :key="i" class="flex justify-between gap-3">
                    <span class="text-slate-700">{{ qty(item) }} {{ item.nombre }}</span>
                    <span class="font-medium text-slate-900 shrink-0">{{ money(item.total) }}</span>
                </div>
                <p v-if="order.details" class="text-slate-700 whitespace-pre-line">{{ order.details }}</p>

                <div class="border-t border-dashed border-slate-200 pt-2 mt-2 space-y-1 text-slate-600">
                    <div class="flex justify-between"><span>Subtotal</span><span>{{ money(order.subtotal) }}</span></div>
                    <div class="flex justify-between"><span>Delivery</span><span>{{ order.delivery ? money(order.delivery) : 'Gratis' }}</span></div>
                </div>
                <div class="flex justify-between items-baseline pt-1">
                    <span class="font-bold text-slate-900">Total</span>
                    <span class="text-2xl font-extrabold text-emerald-600">{{ money(order.total) }}</span>
                </div>
            </div>

            <div class="px-6 pb-6">
                <div v-if="notice" class="rounded-2xl p-4 text-center" :class="status === 'paid' ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'">
                    <p class="font-bold">{{ notice[0] }}</p>
                    <p class="text-sm mt-1">{{ notice[1] }}</p>
                    <p v-if="status === 'paid' && paid_at" class="text-xs mt-2 opacity-70">Pagado el {{ paid_at }}</p>
                </div>

                <template v-else>
                    <div v-if="waitingOrder" class="rounded-2xl p-4 text-center bg-sky-50 text-sky-900 mb-3">
                        <p class="font-bold">Estamos esperando la confirmación de tu pago…</p>
                        <p class="text-sm mt-1">Si pagaste con un código (PagoEfectivo), se confirmará cuando completes el pago. Puedes cerrar esta página.</p>
                    </div>

                    <label class="block text-xs font-bold text-slate-700 mb-1">Correo para tu constancia</label>
                    <input v-model="email" type="email" autocomplete="email" inputmode="email" placeholder="tucorreo@ejemplo.com"
                           class="w-full border border-slate-300 rounded-xl px-3 py-2.5 text-sm focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-500" />

                    <p v-if="error" class="text-sm text-red-600 mt-2">{{ error }}</p>

                    <button @click="pay" :disabled="busy"
                            class="mt-4 w-full bg-emerald-600 hover:bg-emerald-700 disabled:opacity-60 text-white font-bold rounded-xl py-3 text-base transition">
                        {{ busy ? 'Procesando…' : `Pagar ${money(order.total)}` }}
                    </button>

                    <p class="text-[11px] text-slate-500 text-center mt-3">
                        Pago seguro procesado por Culqi. Vence el {{ expires_at }}.
                        <span v-if="checkout?.test_mode" class="block text-amber-600 font-bold mt-1">MODO DE PRUEBA: no se cobrará dinero real.</span>
                    </p>
                </template>
            </div>
        </div>
    </div>
</template>
