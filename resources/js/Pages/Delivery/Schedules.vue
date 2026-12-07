<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { CalendarClock, Package, Pencil, Plus, Trash2, Truck, Wallet, X } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiEmpty, UiField, UiInput } from '@/Components/ui';

const props = defineProps({
    googleRoutes: { type: Object, default: null },
    today: { type: String, required: true },
    weekdays: { type: Array, default: () => [] },
    schedules: { type: Array, default: () => [] },
    exceptions: { type: Array, default: () => [] },
    preview: { type: Array, default: () => [] },
    routeEstimates: { type: Object, default: () => ({ average_speed_kmh: 20, distance_margin_percent: 35, stop_service_minutes: 8 }) },
});

const routeEstimateForm = useForm({
    average_speed_kmh: props.routeEstimates.average_speed_kmh,
    distance_margin_percent: props.routeEstimates.distance_margin_percent,
    stop_service_minutes: props.routeEstimates.stop_service_minutes,
});

function saveRouteEstimateSettings() {
    routeEstimateForm.put(route('delivery.settings.update'), { preserveScroll: true });
}

// Rutas por calles con Google (opcional, solo el superadministrador).
const googleForm = useForm({
    google_routes_key: props.googleRoutes?.configured ? '••••••••' : '',
    google_routes_monthly_limit: props.googleRoutes?.monthly_limit ?? 1000,
});
function saveGoogle() {
    googleForm.put(route('delivery.settings.update'), { preserveScroll: true });
}

const editingScheduleId = ref(null);
const scheduleForm = useForm({
    name: '',
    weekday: 1,
    departure_time: '',
    cutoff_time: '',
    cutoff_days_before: 0,
    max_stops: null,
    is_active: true,
});

const exceptionForm = useForm({
    exception_date: props.today,
    kind: 'closed',
    schedule_id: null,
    name: '',
    departure_time: '',
    cutoff_time: '',
    cutoff_days_before: 0,
    max_stops: null,
    note: '',
});

const exceptionWeekday = computed(() => {
    if (!exceptionForm.exception_date) return null;
    const day = new Date(exceptionForm.exception_date + 'T12:00:00').getDay();
    return ((day + 6) % 7) + 1;
});
const schedulesForExceptionDate = computed(() =>
    props.schedules.filter((schedule) => schedule.weekday === exceptionWeekday.value),
);
const needsSchedule = computed(() => ['cancel', 'override'].includes(exceptionForm.kind));
const needsTimes = computed(() => ['override', 'extra'].includes(exceptionForm.kind));

watch(() => exceptionForm.exception_date, () => {
    if (!schedulesForExceptionDate.value.some((schedule) => schedule.id === Number(exceptionForm.schedule_id))) {
        exceptionForm.schedule_id = null;
    }
});

function weekdayName(value) {
    return props.weekdays.find((day) => day.value === Number(value))?.label ?? '';
}
function cutoffText(item) {
    const relativeDay = Number(item.cutoff_days_before) === 1 ? 'el día anterior' : 'el mismo día';
    return 'Pedidos hasta ' + relativeDay + ' a las ' + item.cutoff_time;
}
function exceptionKind(kind) {
    return ({
        closed: 'Día cerrado',
        cancel: 'Salida cancelada',
        override: 'Salida modificada',
        extra: 'Salida adicional',
    })[kind] ?? kind;
}
function exceptionText(item) {
    if (item.kind === 'closed') return item.note || 'No habrá salidas regulares.';
    if (item.kind === 'cancel') return (item.schedule_name || 'Salida semanal') + (item.note ? ' · ' + item.note : '');
    const name = item.kind === 'extra' ? item.name : item.schedule_name;
    return (name || 'Salida') + ' · sale ' + item.departure_time + ' · ' + cutoffText(item) + (item.max_stops ? ' · máximo ' + item.max_stops + ' pedidos' : '') + (item.note ? ' · ' + item.note : '');
}

function resetSchedule() {
    editingScheduleId.value = null;
    scheduleForm.reset();
    scheduleForm.clearErrors();
}
function editSchedule(schedule) {
    editingScheduleId.value = schedule.id;
    scheduleForm.name = schedule.name;
    scheduleForm.weekday = schedule.weekday;
    scheduleForm.departure_time = schedule.departure_time;
    scheduleForm.cutoff_time = schedule.cutoff_time;
    scheduleForm.cutoff_days_before = schedule.cutoff_days_before;
    scheduleForm.max_stops = schedule.max_stops;
    scheduleForm.is_active = schedule.is_active;
    scheduleForm.clearErrors();
}
function submitSchedule() {
    const options = { preserveScroll: true, onSuccess: resetSchedule };
    if (editingScheduleId.value) {
        scheduleForm.put(route('delivery.schedules.update', editingScheduleId.value), options);
    } else {
        scheduleForm.post(route('delivery.schedules.store'), options);
    }
}
function deleteSchedule(schedule) {
    const message = 'Se eliminará "' + schedule.name + '" y sus excepciones asociadas. ¿Continuar?';
    if (confirm(message)) {
        router.delete(route('delivery.schedules.destroy', schedule.id), { preserveScroll: true });
    }
}
function submitException() {
    exceptionForm.post(route('delivery.schedule-exceptions.store'), {
        preserveScroll: true,
        onSuccess: () => {
            const date = exceptionForm.exception_date;
            exceptionForm.reset();
            exceptionForm.exception_date = date;
            exceptionForm.clearErrors();
        },
    });
}
function deleteException(exception) {
    if (confirm('¿Eliminar esta excepción del calendario?')) {
        router.delete(route('delivery.schedule-exceptions.destroy', exception.id), { preserveScroll: true });
    }
}
</script>

<template>
    <AuthenticatedLayout title="Horarios de delivery">
        <PageHeader title="Horarios de delivery" description="Configura las salidas regulares, la hora límite de pedidos y los días con cambios.">
            <UiButton :href="route('delivery.dispatch')" :icon="CalendarClock" size="sm">Despacho diario</UiButton>
            <UiButton :href="route('delivery.index')" :icon="Truck" size="sm">Repartos</UiButton>
            <UiButton :href="route('delivery.settlement')" :icon="Wallet" size="sm">Caja</UiButton>
        </PageHeader>

        <UiAlert tone="info" class="mb-4">
            La hora límite puede ser el mismo día de la salida o el día anterior. El máximo de pedidos es opcional y sirve como límite operativo de esa salida.
        </UiAlert>

        <UiCard title="Parámetros de ETA aproximado" class="mb-4">
            <form class="space-y-4" @submit.prevent="saveRouteEstimateSettings">
                <p class="text-sm text-fg-muted">
                    El ETA usa la distancia entre coordenadas, este promedio de velocidad y el tiempo de atención. No incluye tráfico en vivo; calibra los valores con tus repartos.
                </p>
                <div class="grid gap-3 sm:grid-cols-3">
                    <UiField label="Velocidad promedio (km/h)" :error="routeEstimateForm.errors.average_speed_kmh">
                        <UiInput v-model.number="routeEstimateForm.average_speed_kmh" type="number" min="5" max="80" step="1" required />
                    </UiField>
                    <UiField label="Margen por calles (%)" :error="routeEstimateForm.errors.distance_margin_percent" hint="Corrige la distancia en línea recta">
                        <UiInput v-model.number="routeEstimateForm.distance_margin_percent" type="number" min="0" max="100" step="1" required />
                    </UiField>
                    <UiField label="Atención por parada (min)" :error="routeEstimateForm.errors.stop_service_minutes">
                        <UiInput v-model.number="routeEstimateForm.stop_service_minutes" type="number" min="0" max="120" step="1" required />
                    </UiField>
                </div>
                <div class="flex justify-end">
                    <UiButton type="submit" variant="primary" :loading="routeEstimateForm.processing">Guardar parámetros</UiButton>
                </div>
            </form>
        </UiCard>

        <UiCard v-if="googleRoutes" title="Rutas por calles con Google (opcional)" class="mb-4">
            <p class="text-sm text-fg-muted">
                Con una clave de Google Cloud (Routes API, con facturación), el orden de las paradas se calcula por calles y tráfico en vez de por distancia en línea recta.
                Sin clave, sin punto de partida, con más de 26 paradas, al llegar al tope del mes o si Google falla, se usa el cálculo de siempre.
            </p>
            <div class="mt-3 flex flex-wrap gap-2 text-xs">
                <UiBadge :tone="googleRoutes.configured ? 'success' : 'neutral'">{{ googleRoutes.configured ? 'Clave configurada' : 'Sin clave' }}</UiBadge>
                <UiBadge tone="info">Este mes: {{ googleRoutes.used }} de {{ googleRoutes.monthly_limit }} consultas</UiBadge>
                <UiBadge v-if="!googleRoutes.has_depot" tone="warning">Falta el punto de partida</UiBadge>
            </div>
            <UiAlert v-if="googleRoutes.last_error" tone="danger" class="mt-3">Último error: {{ googleRoutes.last_error }}</UiAlert>
            <form v-if="googleRoutes.can_manage" class="mt-4 grid gap-3 sm:grid-cols-[1fr_12rem_auto] sm:items-end" @submit.prevent="saveGoogle">
                <UiField label="Clave de API de Google" :error="googleForm.errors.google_routes_key" hint="Restringe la clave a Routes API. Vacía para quitarla.">
                    <UiInput v-model="googleForm.google_routes_key" type="password" autocomplete="off" placeholder="AIza…" @focus="googleForm.google_routes_key.startsWith('••') && (googleForm.google_routes_key = '')" />
                </UiField>
                <UiField label="Tope de consultas al mes" :error="googleForm.errors.google_routes_monthly_limit">
                    <UiInput v-model.number="googleForm.google_routes_monthly_limit" type="number" min="0" max="100000" required />
                </UiField>
                <UiButton type="submit" variant="primary" :loading="googleForm.processing">Guardar</UiButton>
            </form>
            <p v-else class="mt-3 text-xs text-fg-subtle">Solo el superadministrador configura la clave y el tope.</p>
        </UiCard>

        <div class="mb-4 grid gap-4 xl:grid-cols-2">
            <UiCard :title="editingScheduleId ? 'Editar salida semanal' : 'Agregar salida semanal'">
                <form id="delivery-schedule-form" class="grid gap-3 sm:grid-cols-2" @submit.prevent="submitSchedule">
                    <UiField label="Nombre de la salida" :error="scheduleForm.errors.name" required class="sm:col-span-2">
                        <UiInput v-model="scheduleForm.name" maxlength="80" placeholder="Ej.: Salida de la mañana" required />
                    </UiField>
                    <UiField label="Día de la semana" :error="scheduleForm.errors.weekday" required>
                        <select v-model.number="scheduleForm.weekday" class="ui-input w-full" required>
                            <option v-for="day in weekdays" :key="day.value" :value="day.value">{{ day.label }}</option>
                        </select>
                    </UiField>
                    <UiField label="Hora de salida" :error="scheduleForm.errors.departure_time" required>
                        <UiInput v-model="scheduleForm.departure_time" type="time" required />
                    </UiField>
                    <UiField label="Hora límite para pedidos" :error="scheduleForm.errors.cutoff_time" required>
                        <UiInput v-model="scheduleForm.cutoff_time" type="time" required />
                    </UiField>
                    <UiField label="La hora límite aplica">
                        <select v-model.number="scheduleForm.cutoff_days_before" class="ui-input w-full">
                            <option :value="0">El mismo día</option>
                            <option :value="1">El día anterior</option>
                        </select>
                    </UiField>
                    <UiField label="Máximo de pedidos" :error="scheduleForm.errors.max_stops" hint="Opcional">
                        <UiInput v-model.number="scheduleForm.max_stops" type="number" min="1" max="250" placeholder="Sin límite" />
                    </UiField>
                    <label class="flex items-center gap-2 self-end pb-2 text-sm text-fg">
                        <input v-model="scheduleForm.is_active" type="checkbox" class="ui-checkbox" />
                        Salida activa
                    </label>
                </form>
                <template #footer>
                    <div class="flex justify-end gap-2">
                        <UiButton v-if="editingScheduleId" variant="ghost" :icon="X" @click="resetSchedule">Cancelar</UiButton>
                        <UiButton type="submit" form="delivery-schedule-form" variant="primary" :icon="editingScheduleId ? Pencil : Plus" :loading="scheduleForm.processing">
                            {{ editingScheduleId ? 'Guardar cambios' : 'Agregar salida' }}
                        </UiButton>
                    </div>
                </template>
            </UiCard>

            <UiCard title="Próximas dos semanas" :padded="false">
                <div class="divide-y divide-line">
                    <div v-for="day in preview" :key="day.date" class="flex flex-col gap-2 p-3 sm:flex-row sm:items-start sm:justify-between">
                        <div class="min-w-28">
                            <p class="font-medium text-fg">{{ day.weekday }}</p>
                            <p class="text-xs text-fg-subtle">{{ day.date }}</p>
                        </div>
                        <div class="flex-1 space-y-1">
                            <UiBadge v-if="day.closed" tone="warning">Cerrado</UiBadge>
                            <p v-if="day.closed && day.note" class="text-xs text-fg-muted">{{ day.note }}</p>
                            <p v-if="!day.runs.length && !day.closed" class="text-xs text-fg-subtle">Sin salidas configuradas</p>
                            <div v-for="(run, index) in day.runs" :key="run.name + run.departure_time + index" class="text-sm">
                                <span class="font-medium text-fg">{{ run.name }}</span>
                                <span class="text-fg-muted"> · sale {{ run.departure_time }} · {{ cutoffText(run) }}</span>
                                <span v-if="run.max_stops" class="text-fg-subtle"> · hasta {{ run.max_stops }} pedidos</span>
                            </div>
                        </div>
                    </div>
                </div>
            </UiCard>
        </div>

        <UiCard title="Salidas semanales" :padded="false" class="mb-4">
            <UiEmpty v-if="!schedules.length" :icon="CalendarClock" title="No hay salidas semanales" description="Agrega los días y horarios habituales de reparto." compact />
            <div v-else class="divide-y divide-line">
                <div v-for="schedule in schedules" :key="schedule.id" class="flex flex-wrap items-center justify-between gap-3 p-3">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-fg">{{ schedule.name }} <span class="text-fg-subtle">· {{ weekdayName(schedule.weekday) }}</span></p>
                        <p class="text-sm text-fg-muted">Sale {{ schedule.departure_time }} · {{ cutoffText(schedule) }}<span v-if="schedule.max_stops"> · máximo {{ schedule.max_stops }} pedidos</span></p>
                    </div>
                    <div class="flex items-center gap-2">
                        <UiBadge :tone="schedule.is_active ? 'success' : 'neutral'">{{ schedule.is_active ? 'Activa' : 'Pausada' }}</UiBadge>
                        <UiButton size="xs" variant="ghost" icon-only :icon="Pencil" aria-label="Editar salida" @click="editSchedule(schedule)" />
                        <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar salida" @click="deleteSchedule(schedule)" />
                    </div>
                </div>
            </div>
        </UiCard>

        <div class="grid gap-4 xl:grid-cols-2">
            <UiCard title="Agregar excepción por fecha">
                <form id="delivery-exception-form" class="grid gap-3 sm:grid-cols-2" @submit.prevent="submitException">
                    <UiField label="Fecha" :error="exceptionForm.errors.exception_date" required>
                        <UiInput v-model="exceptionForm.exception_date" type="date" :min="today" required />
                    </UiField>
                    <UiField label="Tipo de excepción" :error="exceptionForm.errors.kind" required>
                        <select v-model="exceptionForm.kind" class="ui-input w-full" required>
                            <option value="closed">Cerrar el día</option>
                            <option value="cancel">Cancelar una salida</option>
                            <option value="override">Cambiar una salida</option>
                            <option value="extra">Agregar una salida adicional</option>
                        </select>
                    </UiField>
                    <UiField v-if="needsSchedule" label="Salida semanal" :error="exceptionForm.errors.schedule_id" required class="sm:col-span-2">
                        <select v-model.number="exceptionForm.schedule_id" class="ui-input w-full" required>
                            <option :value="null">Elige una salida</option>
                            <option v-for="schedule in schedulesForExceptionDate" :key="schedule.id" :value="schedule.id">
                                {{ schedule.name }} · {{ weekdayName(schedule.weekday) }} · {{ schedule.departure_time }}
                            </option>
                        </select>
                        <p v-if="!schedulesForExceptionDate.length" class="mt-1 text-xs text-fg-subtle">No hay salidas semanales para ese día.</p>
                    </UiField>
                    <UiField v-if="exceptionForm.kind === 'extra'" label="Nombre de la salida" :error="exceptionForm.errors.name" required class="sm:col-span-2">
                        <UiInput v-model="exceptionForm.name" maxlength="80" placeholder="Ej.: Salida especial" required />
                    </UiField>
                    <template v-if="needsTimes">
                        <UiField label="Hora de salida" :error="exceptionForm.errors.departure_time" required>
                            <UiInput v-model="exceptionForm.departure_time" type="time" required />
                        </UiField>
                        <UiField label="Hora límite para pedidos" :error="exceptionForm.errors.cutoff_time" required>
                            <UiInput v-model="exceptionForm.cutoff_time" type="time" required />
                        </UiField>
                        <UiField label="La hora límite aplica">
                            <select v-model.number="exceptionForm.cutoff_days_before" class="ui-input w-full">
                                <option :value="0">El mismo día</option>
                                <option :value="1">El día anterior</option>
                            </select>
                        </UiField>
                        <UiField label="Máximo de pedidos" :error="exceptionForm.errors.max_stops" hint="Opcional">
                            <UiInput v-model.number="exceptionForm.max_stops" type="number" min="1" max="250" placeholder="Sin límite" />
                        </UiField>
                    </template>
                    <UiField label="Motivo o nota" :error="exceptionForm.errors.note" class="sm:col-span-2">
                        <UiInput v-model="exceptionForm.note" maxlength="255" placeholder="Opcional: feriado, cambio de horario…" />
                    </UiField>
                </form>
                <template #footer>
                    <div class="flex justify-end">
                        <UiButton type="submit" form="delivery-exception-form" variant="primary" :icon="Plus" :loading="exceptionForm.processing">Guardar excepción</UiButton>
                    </div>
                </template>
            </UiCard>

            <UiCard title="Excepciones futuras" :padded="false">
                <UiEmpty v-if="!exceptions.length" :icon="CalendarClock" title="No hay excepciones" description="Los cambios de horario y cierres aparecerán aquí." compact />
                <div v-else class="divide-y divide-line">
                    <div v-for="exception in exceptions" :key="exception.id" class="flex items-start justify-between gap-3 p-3">
                        <div class="min-w-0">
                            <p class="font-medium text-fg">{{ exception.exception_date }} · {{ exceptionKind(exception.kind) }}</p>
                            <p class="text-sm text-fg-muted">{{ exceptionText(exception) }}</p>
                        </div>
                        <UiButton size="xs" variant="danger-soft" icon-only :icon="Trash2" aria-label="Eliminar excepción" @click="deleteException(exception)" />
                    </div>
                </div>
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
