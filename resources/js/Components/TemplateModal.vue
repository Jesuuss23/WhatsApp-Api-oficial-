<script setup>
import { computed, onMounted, ref } from 'vue';
import { ChevronLeft, FileText, Search } from 'lucide-vue-next';
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiField from '@/Components/ui/UiField.vue';
import UiBadge from '@/Components/ui/UiBadge.vue';
import UiEmpty from '@/Components/ui/UiEmpty.vue';

const props = defineProps({
    conversationId: Number,
});
const emit = defineEmits(['close']);

const templates = ref([]);
const selected = ref(null);
const params = ref([]);
const query = ref('');
const sending = ref(false);
const loaded = ref(false);
const filtered = computed(() => templates.value.filter((t) => (t.name || '').toLowerCase().includes(query.value.toLowerCase())));
const bodyText = computed(() => selected.value?.components?.find((c) => c.type === 'BODY')?.text || '');
const previewText = computed(() => params.value.reduce((txt, v, i) => txt.replace(`{{${i + 1}}}`, v || `{{${i + 1}}}`), bodyText.value));

async function load() {
    try {
        // Las plantillas de la línea por la que va este chat.
        const base = typeof route === 'function' ? route('templates.index') : '/api/templates';
        const url = props.conversationId ? `${base}?conversation=${props.conversationId}` : base;

        const res = await fetch(url, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': window.xsrfToken()
            }
        });

        if (!res.ok) {
            const body = await res.json().catch(() => ({}));
            throw new Error(body?.error || `Error en el servidor (Status HTTP: ${res.status})`);
        }

        const data = await res.json();
        templates.value = data;
        loaded.value = true;
    } catch (e) {
        console.error('Error al consultar /api/templates:', e);
        alert(`No se pudieron cargar las plantillas: ${e.message}`);
    }
}

function select(tpl) {
    selected.value = tpl;
    // Detectar variables {{1}}, {{2}}, etc.
    const matches = tpl.components?.find(c => c.type === 'BODY')?.text?.match(/\{\{\d+\}\}/g) || [];
    params.value = matches.map(() => '');
}

async function send() {
    const body = {
        template_name: selected.value.name,
        language: selected.value.language,
        parameters: params.value,
    };
    sending.value = true;
    try {
        const res = await fetch(route('templates.send', props.conversationId), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': window.xsrfToken(),
            },
            body: JSON.stringify(body),
        });
        if (res.ok) {
            emit('close');
        } else {
            const err = await res.json();
            alert(err.error || 'Error al enviar');
        }
    } catch (e) {
        alert('Error de conexión');
    } finally {
        sending.value = false;
    }
}

onMounted(load);
</script>

<template>
    <UiModal :title="selected ? selected.name : 'Enviar plantilla'" :description="selected ? null : 'Plantillas aprobadas por Meta. Sirven para escribir fuera de la ventana de 24 h.'" size="md" @close="emit('close')">
        <template v-if="!selected">
            <UiInput v-model="query" :icon="Search" placeholder="Buscar plantilla" class="mb-3" />
            <ul class="space-y-1.5">
                <li v-for="tpl in filtered" :key="tpl.id">
                    <button type="button" class="flex w-full items-center gap-3 rounded-lg border border-line px-3 py-2.5 text-left hover:border-primary hover:bg-primary-soft/40" @click="select(tpl)">
                        <FileText class="h-4 w-4 shrink-0 text-fg-subtle" />
                        <span class="min-w-0 flex-1 truncate text-sm font-medium text-fg">{{ tpl.name || 'Plantilla sin nombre' }}</span>
                        <UiBadge size="xs">{{ tpl.category || 'UTILITY' }}</UiBadge>
                        <span class="text-2xs uppercase text-fg-subtle">{{ tpl.language }}</span>
                    </button>
                </li>
            </ul>
            <UiEmpty v-if="loaded && !filtered.length" compact title="Sin plantillas" description="Crea y aprueba plantillas en el administrador de WhatsApp de Meta." />
        </template>

        <template v-else>
            <button type="button" class="mb-3 inline-flex items-center gap-1 text-xs font-medium text-fg-subtle hover:text-fg" @click="selected = null"><ChevronLeft class="h-3.5 w-3.5" /> Otras plantillas</button>
            <div v-if="bodyText" class="mb-4 whitespace-pre-wrap rounded-xl bg-bubble-out p-3 text-sm text-fg">{{ previewText }}</div>
            <p v-if="!params.length" class="text-sm text-fg-subtle">Esta plantilla no tiene variables.</p>
            <div class="space-y-3">
                <UiField v-for="(param, i) in params" :key="i" :label="`Variable {{${i + 1}}}`">
                    <UiInput v-model="params[i]" />
                </UiField>
            </div>
        </template>

        <template v-if="selected" #footer>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton variant="primary" :loading="sending" @click="send">Enviar plantilla</UiButton>
        </template>
    </UiModal>
</template>
