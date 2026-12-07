<script setup>
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { Megaphone, Clock, MessageSquareHeart, ShoppingCart, Star, Truck, UserX, PackageCheck, CheckCircle2, ChefHat, PackageOpen, MapPin, CircleSlash } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiButton, UiCard, UiField, UiInput, UiStat, UiSwitch, UiTextarea } from '@/Components/ui';
import TemplateFields from '@/Components/Messaging/TemplateFields.vue';
import WhatsAppPreview from '@/Components/Messaging/WhatsAppPreview.vue';

const props = defineProps({
    events: Object,
    labels: Object,
    templates: Array,
    templatesSyncedAt: String,
    orderVars: Object,
    contactVars: Object,
    stats: Object,
    recentRatings: Array,
});

const appName = usePage().props.appName || 'tu negocio';
const form = useForm({ events: JSON.parse(JSON.stringify(props.events)) });

const sections = [
    { key: 'order_confirmed', icon: CheckCircle2, when: 'Cuando el pedido pasa a «Aprobado para delivery» (pago validado o contra entrega aprobado).' },
    { key: 'order_preparing', icon: ChefHat, when: 'Cuando tu otro sistema avisa que el pedido se está preparando (ver Sistema de pedidos).' },
    { key: 'order_dispatched', icon: PackageOpen, when: 'Cuando tu otro sistema avisa que el pedido salió del local o almacén.' },
    { key: 'order_on_route', icon: Truck, when: 'Cuando el pedido pasa a «En ruta» con su repartidor.' },
    { key: 'order_arrived', icon: MapPin, when: 'Cuando el repartidor marca que llegó a la dirección. El aviso está apagado hasta que lo actives.' },
    { key: 'order_delivered', icon: PackageCheck, when: 'Cuando el repartidor confirma la entrega con la foto.' },
    { key: 'order_failed', icon: CircleSlash, when: 'Cuando el repartidor marca «No entregado». {motivo} dice por qué (no responde, otro horario…).' },
    { key: 'cart_reminder', icon: ShoppingCart, when: 'La IA buscó productos o cotizó el envío, el cliente dejó de escribir y no hizo el pedido. Una vez por cotización; nunca a quien pidió la baja.' },
    { key: 'survey', icon: Star, when: 'Después de entregar. El cliente responde del 1 al 5; si da 1 o 2 llega una alerta al equipo.' },
];

const isOrder = (key) => key !== 'cart_reminder';
const varsFor = (key) => (isOrder(key) ? props.orderVars : props.contactVars);
const sampleFor = (key) => (isOrder(key)
    ? { cliente: 'Rosa', nombre: 'Rosa', pedido: '1024', total: '85.00', detalle: '2 cuyes enteros', repartidor: 'Luis', direccion: 'Av. Los Olivos 123', distrito: 'Los Olivos', seguimiento: 'https://tu-panel/seguimiento/abc123', motivo: 'cliente no responde', negocio: appName }
    : { nombre: 'Rosa', cliente: 'Rosa', ultima_compra: '12/10/2026', negocio: appName });
const render = (text, sample) => String(text || '').replace(/\{([a-z_]+)\}/g, (m, k) => (k in sample ? sample[k] : m));
const addVar = (key, v) => {
    form.events[key].text = `${form.events[key].text || ''}{${v}}`;
};

const surveyRows = ['⭐⭐⭐⭐⭐', '⭐⭐⭐⭐', '⭐⭐⭐', '⭐⭐', '⭐'];
const ratingLabel = computed(() => (props.stats.rating_count ? `${props.stats.rating_avg} / 5` : '—'));

function save() {
    form.put(route('customer-messages.update'), { preserveScroll: true });
}
</script>

<template>
    <AuthenticatedLayout title="Avisos automáticos">
        <PageHeader title="Avisos automáticos" description="Mensajes que el sistema envía solo al cliente: estado del pedido, recordatorio de carrito y encuesta.">
            <UiButton :href="route('campaigns.index')" :icon="Megaphone">Campañas</UiButton>
        </PageHeader>

        <div class="mx-auto max-w-5xl space-y-4">
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <UiStat label="Avisos enviados" :value="stats.notices" hint="Últimos 30 días" :icon="MessageSquareHeart" />
                <UiStat label="Carritos recordados" :value="stats.carts" hint="Últimos 30 días" :icon="ShoppingCart" tone="accent" />
                <UiStat label="Nota de las entregas" :value="ratingLabel" :hint="stats.rating_count ? `${stats.rating_count} respuestas · ${stats.rating_low} con 1 o 2` : 'Sin respuestas todavía'" :icon="Star" tone="warning" />
                <UiStat label="No reciben promociones" :value="stats.opt_outs" hint="Escribieron BAJA o se les quitó" :icon="UserX" tone="danger" />
            </div>

            <UiAlert tone="info">
                WhatsApp solo permite texto libre si el cliente escribió en las últimas 24 horas. Pasado ese tiempo se usa la plantilla aprobada que elijas; si el aviso no tiene plantilla, no se envía.
                <span v-if="templatesSyncedAt" class="block text-xs opacity-80">Plantillas leídas de Meta el {{ templatesSyncedAt }}.</span>
            </UiAlert>

            <form class="space-y-4" @submit.prevent="save">
                <UiCard v-for="s in sections" :key="s.key">
                    <template #header>
                        <div class="flex w-full flex-wrap items-start justify-between gap-3">
                            <div class="flex min-w-0 items-start gap-3">
                                <span class="mt-0.5 rounded-lg bg-primary-soft p-2 text-primary"><component :is="s.icon" class="h-4 w-4" /></span>
                                <div class="min-w-0">
                                    <h3 class="font-semibold text-fg">{{ labels[s.key] }}</h3>
                                    <p class="text-xs text-fg-subtle">{{ s.when }}</p>
                                </div>
                            </div>
                            <UiSwitch v-model="form.events[s.key].enabled" :label="form.events[s.key].enabled ? 'Activo' : 'Apagado'" />
                        </div>
                    </template>

                    <div :class="['grid gap-5 lg:grid-cols-2', !form.events[s.key].enabled && 'opacity-60']">
                        <div class="space-y-3">
                            <UiField v-if="s.key === 'cart_reminder'" label="Esperar sin respuesta (horas)" hint="Entre 1 y 23, para que salga dentro de las 24 h." :error="form.errors['events.cart_reminder.delay_hours']">
                                <UiInput v-model.number="form.events.cart_reminder.delay_hours" type="number" min="1" max="23" class="w-28" />
                            </UiField>
                            <UiField v-if="s.key === 'survey'" label="Enviar después de entregar (minutos)" :error="form.errors['events.survey.delay_minutes']">
                                <UiInput v-model.number="form.events.survey.delay_minutes" type="number" min="0" max="1440" class="w-28" />
                            </UiField>
                            <UiField label="Mensaje (cliente activo en las últimas 24 h)" :error="form.errors[`events.${s.key}.text`]">
                                <UiTextarea v-model="form.events[s.key].text" rows="3" />
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <button v-for="(label, v) in varsFor(s.key)" :key="v" type="button" class="rounded bg-subtle px-1.5 py-0.5 text-2xs text-fg-muted hover:bg-primary-soft hover:text-primary" :title="label" @click="addVar(s.key, v)">{{ '{' + v + '}' }}</button>
                                </div>
                            </UiField>
                            <WhatsAppPreview :body="render(form.events[s.key].text, sampleFor(s.key))" :buttons="s.key === 'survey' ? ['Calificar'] : []" label="Dentro de las 24 h" />
                            <p v-if="s.key === 'survey'" class="text-2xs text-fg-subtle">El botón «Calificar» abre las opciones {{ surveyRows.join(' · ') }}. También vale responder con un número.</p>
                        </div>
                        <div class="space-y-2">
                            <p class="ui-label flex items-center gap-1.5"><Clock class="h-3.5 w-3.5" /> Si pasaron más de 24 h</p>
                            <TemplateFields
                                v-model="form.events[s.key].template"
                                :templates="templates"
                                :vars="varsFor(s.key)"
                                :sample="sampleFor(s.key)"
                                :errors="form.errors"
                                :error-key="`events.${s.key}.template`"
                                optional
                            />
                        </div>
                    </div>
                </UiCard>

                <div class="sticky bottom-0 z-10 -mx-4 flex items-center justify-end gap-3 border-t border-line bg-canvas/90 px-4 py-3 backdrop-blur sm:mx-0 sm:rounded-xl sm:border">
                    <span v-if="form.isDirty" class="mr-auto text-xs text-fg-subtle">Tienes cambios sin guardar.</span>
                    <UiButton type="submit" variant="primary" :loading="form.processing">Guardar avisos</UiButton>
                </div>
            </form>

            <UiCard v-if="recentRatings.length" title="Últimas calificaciones" flush>
                <ul class="divide-y divide-line">
                    <li v-for="r in recentRatings" :key="r.id" class="flex items-center gap-3 px-5 py-2.5 text-sm">
                        <span :class="['inline-flex w-12 items-center gap-1 font-semibold', r.rating <= 2 ? 'text-danger' : 'text-warning']"><Star class="h-3.5 w-3.5 fill-current" />{{ r.rating }}</span>
                        <span class="min-w-0 flex-1 truncate text-fg">{{ r.client }} · pedido #{{ r.id }}</span>
                        <span class="text-xs text-fg-subtle">{{ r.at }}</span>
                        <Link v-if="r.conversation_id" :href="route('chat.show', r.conversation_id)" class="ui-link text-xs">Ver chat</Link>
                    </li>
                </ul>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
