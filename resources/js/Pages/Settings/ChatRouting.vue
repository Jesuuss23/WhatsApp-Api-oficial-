<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { CalendarClock, Clock, Coffee, Copy, Inbox, Pencil, Plus, Trash2, Users } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiBadge, UiButton, UiCard, UiField, UiInput, UiModal, UiStat, UiSwitch, UiTable } from '@/Components/ui';

const props = defineProps({
    settings: Object,
    agents: Array,
    waiting: Number,
    days: Object,
});

const form = useForm({ ...props.settings });
const save = () => form.put(route('chat-routing.update'), { preserveScroll: true });

const available = computed(() => props.agents.filter((a) => a.available).length);
const withShift = computed(() => props.agents.filter((a) => Object.keys(a.shift || {}).length).length);

const dayKeys = computed(() => Object.keys(props.days));
const short = (d) => props.days[d].slice(0, 3);
/** «09:00» → «9», «13:30» → «13:30»: la tabla entra en una pantalla. */
const hour = (t) => (t.endsWith(':00') ? String(Number(t.slice(0, 2))) : t.replace(/^0/, ''));

// ---------------------------------------------------------------------
// Editar horario de un asesor
// ---------------------------------------------------------------------
const editing = ref(null);
const agentForm = useForm({ shift: {}, max_open_chats: null });

function edit(agent) {
    editing.value = agent;
    const shift = {};
    dayKeys.value.forEach((d) => (shift[d] = (agent.shift?.[d] || []).map((r) => [r[0], r[1]])));
    agentForm.defaults({ shift, max_open_chats: agent.max_open_chats });
    agentForm.reset();
    agentForm.clearErrors();
}
function addRange(d) {
    const last = agentForm.shift[d].at(-1);
    agentForm.shift[d].push(last ? [last[1], last[1] < '20:00' ? '20:00' : '23:00'] : ['09:00', '18:00']);
}
function copyToWeekdays(d) {
    ['1', '2', '3', '4', '5'].forEach((k) => k !== d && (agentForm.shift[k] = agentForm.shift[d].map((r) => [...r])));
}
function saveAgent() {
    agentForm.put(route('chat-routing.agent', editing.value.id), { preserveScroll: true, onSuccess: () => (editing.value = null) });
}
const firstError = computed(() => Object.values(agentForm.errors)[0]);

function statusTone(a) {
    if (a.available) return 'success';
    if (a.reason === 'En pausa' || a.reason === 'Llegó a su tope') return 'warning';
    return 'neutral';
}
</script>

<template>
    <AuthenticatedLayout title="Turnos de chats">
        <PageHeader title="Turnos de chats" description="Los chats que pasan a una persona se asignan solos al asesor que está de turno y tiene menos chats abiertos." />

        <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <UiStat label="Disponibles ahora" :value="available" :icon="Users" :tone="available ? 'success' : 'warning'" :hint="`de ${agents.length} que atienden chats`" />
            <UiStat label="Con horario" :value="withShift" :icon="CalendarClock" tone="info" :hint="withShift < agents.length ? 'Sin horario no reciben chats automáticos' : 'Todos tienen horario'" />
            <UiStat label="Chats abiertos" :value="agents.reduce((n, a) => n + a.load, 0)" :icon="Inbox" tone="accent" />
            <UiStat label="En cola" :value="waiting" :icon="Clock" :tone="waiting ? 'danger' : 'success'" :hint="waiting ? 'Esperan a alguien de turno' : 'Nadie esperando'" />
        </div>

        <UiCard title="Reparto automático" class="mb-6">
            <form class="space-y-4" @submit.prevent="save">
                <UiSwitch v-model="form.is_active" label="Asignar chats automáticamente" description="Cuando la IA deriva un chat o lo pasas a una persona y nadie lo tiene, se asigna al asesor de turno con menos carga. A igual carga, al que hace más tiempo no recibe uno." />
                <div class="grid gap-4 sm:grid-cols-2">
                    <UiField label="Tope de chats abiertos por asesor" hint="Se usa si el asesor no tiene uno propio. Vacío: sin tope." :error="form.errors.default_max_chats" for="default-max">
                        <UiInput id="default-max" v-model.number="form.default_max_chats" type="number" min="1" max="200" placeholder="Sin tope" />
                    </UiField>
                    <UiField label="Avisar si un chat espera más de (minutos)" hint="Al supervisor, cuando no hay nadie de turno disponible." :error="form.errors.alert_after_minutes" for="alert-after">
                        <UiInput id="alert-after" v-model.number="form.alert_after_minutes" type="number" min="1" max="240" />
                    </UiField>
                </div>
                <div class="flex justify-end">
                    <UiButton type="submit" variant="primary" :loading="form.processing" :disabled="!form.isDirty">Guardar</UiButton>
                </div>
            </form>
        </UiCard>

        <UiCard title="Asesores" description="Horario de cada uno (hora de Lima). Un tramo que termina antes de empezar cruza la medianoche." flush>
            <UiAlert v-if="!agents.length" tone="info" class="m-4">No hay usuarios activos con acceso a los chats.</UiAlert>
            <UiTable v-else min-width="860px">
                <thead>
                    <tr>
                        <th>Asesor</th>
                        <th>Ahora</th>
                        <th>Chats abiertos</th>
                        <th v-for="d in dayKeys" :key="d" class="text-center">{{ short(d) }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="a in agents" :key="a.id">
                        <td>
                            <p class="font-medium text-fg">{{ a.name }}</p>
                            <p class="text-xs text-fg-subtle">{{ a.role }}</p>
                        </td>
                        <td>
                            <UiBadge :tone="statusTone(a)" :icon="a.reason === 'En pausa' ? Coffee : null">{{ a.available ? 'Recibe chats' : a.reason }}</UiBadge>
                            <p v-if="a.today" class="mt-1 text-2xs text-fg-subtle">Hoy {{ a.today }}</p>
                        </td>
                        <td class="tabular-nums">
                            {{ a.load }}<span class="text-fg-subtle"> / {{ a.max ?? '∞' }}</span>
                        </td>
                        <td v-for="d in dayKeys" :key="d" class="whitespace-pre-line text-center text-xs leading-snug tabular-nums text-fg-muted">
                            {{ (a.shift?.[d] || []).map((r) => `${hour(r[0])}–${hour(r[1])}`).join('\n') || '—' }}
                        </td>
                        <td class="text-right">
                            <UiButton size="sm" :icon="Pencil" @click="edit(a)">Horario</UiButton>
                        </td>
                    </tr>
                </tbody>
            </UiTable>
        </UiCard>

        <UiModal :show="!!editing" :title="editing ? `Horario de ${editing.name}` : ''" description="Hasta tres tramos por día, por ejemplo 09:00–13:00 y 15:00–19:00." size="lg" @close="editing = null">
            <div v-if="editing" class="space-y-3">
                <div v-for="d in dayKeys" :key="d" class="flex flex-col gap-2 border-b border-line pb-3 last:border-0 sm:flex-row sm:items-start">
                    <p class="w-24 shrink-0 pt-1.5 text-sm font-medium text-fg">{{ days[d] }}</p>
                    <div class="flex-1 space-y-2">
                        <p v-if="!agentForm.shift[d].length" class="pt-1.5 text-sm text-fg-subtle">No atiende</p>
                        <div v-for="(r, i) in agentForm.shift[d]" :key="i" class="flex items-center gap-2">
                            <input v-model="r[0]" type="time" class="ui-input w-32" :aria-label="`${days[d]} desde`" />
                            <span class="text-fg-subtle">a</span>
                            <input v-model="r[1]" type="time" class="ui-input w-32" :aria-label="`${days[d]} hasta`" />
                            <span v-if="r[1] && r[0] && r[1] < r[0]" class="text-2xs text-fg-subtle">hasta el día siguiente</span>
                            <UiButton size="sm" variant="ghost" :icon="Trash2" icon-only :aria-label="`Quitar tramo del ${days[d]}`" @click="agentForm.shift[d].splice(i, 1)" />
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-1 sm:w-36 sm:flex-col sm:items-end">
                        <UiButton v-if="agentForm.shift[d].length < 3" size="sm" variant="ghost" :icon="Plus" @click="addRange(d)">Tramo</UiButton>
                        <UiButton v-if="d === '1' && agentForm.shift[d].length" size="sm" variant="ghost" :icon="Copy" @click="copyToWeekdays(d)">A lun–vie</UiButton>
                    </div>
                </div>
                <UiField label="Tope de chats abiertos" :hint="`Vacío: usa el tope general (${settings.default_max_chats ?? 'sin tope'}).`" :error="agentForm.errors.max_open_chats" for="agent-max">
                    <UiInput id="agent-max" v-model.number="agentForm.max_open_chats" type="number" min="1" max="200" class="max-w-40" />
                </UiField>
                <UiAlert v-if="firstError" tone="danger">{{ firstError }}</UiAlert>
            </div>
            <template #footer>
                <UiButton @click="editing = null">Cancelar</UiButton>
                <UiButton variant="primary" :loading="agentForm.processing" @click="saveAgent">Guardar horario</UiButton>
            </template>
        </UiModal>
    </AuthenticatedLayout>
</template>
