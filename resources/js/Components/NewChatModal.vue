<script setup>
import { computed, ref, onMounted, watch } from 'vue';
import { useForm, router } from '@inertiajs/vue3';
import { ChevronLeft, FileText, Phone } from 'lucide-vue-next';
import UiTextarea from '@/Components/ui/UiTextarea.vue';
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiField from '@/Components/ui/UiField.vue';
import UiAlert from '@/Components/ui/UiAlert.vue';
import UiSelect from '@/Components/ui/UiSelect.vue';
import { useLines } from '@/lib/lines';

const emit = defineEmits(['close']);

const form = useForm({
    phone: '',
    template_name: '',
    language: 'es',
    parameters: [],
    whatsapp_account_id: null,
    personal_account_id: null,
    message: '',
});
const { lines, personal } = useLines();

/*
 * «Escribir desde»: líneas de la API de WhatsApp (empiezan con plantilla) y
 * números de Evolution conectados (texto libre, sin plantilla).
 */
const senders = computed(() => [
    ...lines.value.map((l) => ({ key: `o${l.id}`, kind: 'api', id: l.id, label: l.label })),
    ...personal.value.map((p) => ({ key: `p${p.id}`, kind: 'evo', id: p.id, label: p.phone ? `${p.name} · +${p.phone}` : p.name })),
]);
const sender = ref((lines.value.find((l) => l.is_default) ?? lines.value[0]) ? `o${(lines.value.find((l) => l.is_default) ?? lines.value[0]).id}` : senders.value[0]?.key ?? null);
const current = computed(() => senders.value.find((x) => x.key === sender.value) ?? null);
const isPersonal = computed(() => current.value?.kind === 'evo');
const canSubmit = computed(() => !!form.phone && (isPersonal.value ? !!form.message.trim() : !!form.template_name));

const templates = ref([]);
const templatesError = ref('');
const loadingTemplates = ref(false);
const selectedTemplate = ref(null);

// Las plantillas son de cada número (de su cuenta de WhatsApp Business): se cargan las del elegido.
async function loadTemplates() {
    templates.value = [];
    templatesError.value = '';
    selectedTemplate.value = null;
    form.template_name = '';
    if (!current.value || isPersonal.value) return;
    loadingTemplates.value = true;
    const line = current.value.id;
    try {
        const res = await fetch(`/api/templates?line=${line}`, { headers: { Accept: 'application/json' } });
        const data = await res.json();
        if (current.value?.id !== line || isPersonal.value) return; // cambió de número mientras cargaba
        if (!res.ok) {
            templatesError.value = data?.error || 'No se pudieron cargar las plantillas de este número.';
        } else {
            templates.value = Array.isArray(data) ? data : [];
        }
    } catch (e) {
        templatesError.value = 'No se pudieron cargar las plantillas de este número.';
    } finally {
        loadingTemplates.value = false;
    }
}
onMounted(loadTemplates);
watch(sender, loadTemplates);

const selectTemplate = (tpl) => {
    selectedTemplate.value = tpl;
    form.template_name = tpl.name;
    form.language = tpl.language; 
    
    const matches = tpl.components?.find(c => c.type === 'BODY')?.text?.match(/\{\{\d+\}\}/g) || [];
    form.parameters = matches.map(() => '');
};

const sendTemplate = () => {
    form.transform((data) => ({
        ...data,
        whatsapp_account_id: current.value?.kind === 'api' && lines.value.length > 1 ? current.value.id : null,
        personal_account_id: isPersonal.value ? current.value.id : null,
    })).post(route('chat.new-conversation'), {
        onSuccess: (page) => {
            const conversationId = page.props.flash?.conversation_id;
            if (conversationId) {
                router.get(route('chat.show', conversationId));
            }
            emit('close');
        },
        onError: (errors) => {
            console.error('Errores al enviar:', errors);
        }
    });
};
</script>

<template>
    <UiModal title="Nuevo chat" :description="isPersonal ? 'Desde un número de Evolution se escribe directo, sin plantilla.' : 'WhatsApp exige empezar con una plantilla aprobada.'" size="md" @close="emit('close')">
        <div class="space-y-4">
            <UiField label="Número de WhatsApp" hint="Con código de país y sin +, por ejemplo 51987654321." :error="form.errors.phone">
                <UiInput v-model="form.phone" :icon="Phone" inputmode="tel" placeholder="51987654321" autofocus />
            </UiField>

            <UiField v-if="senders.length > 1" label="Escribir desde" hint="El chat seguirá por este número." :error="form.errors.whatsapp_account_id || form.errors.personal_account_id">
                <UiSelect v-model="sender">
                    <optgroup v-if="lines.length" label="API WhatsApp">
                        <option v-for="x in senders.filter((x) => x.kind === 'api')" :key="x.key" :value="x.key">{{ x.label }}</option>
                    </optgroup>
                    <optgroup v-if="personal.length" label="Evolution">
                        <option v-for="x in senders.filter((x) => x.kind === 'evo')" :key="x.key" :value="x.key">{{ x.label }}</option>
                    </optgroup>
                </UiSelect>
            </UiField>

            <UiField v-if="isPersonal" label="Mensaje" hint="Sale por la cola del número, con su pausa y «escribiendo…»." :error="form.errors.message">
                <UiTextarea v-model="form.message" rows="4" maxlength="4096" placeholder="Hola, te escribo de…" />
            </UiField>

            <UiField v-else-if="!selectedTemplate" label="Plantilla">
                <ul class="max-h-56 space-y-1.5 overflow-y-auto">
                    <li v-for="tpl in templates" :key="tpl.id">
                        <button type="button" class="flex w-full items-center gap-3 rounded-lg border border-line px-3 py-2 text-left hover:border-primary hover:bg-primary-soft/40" @click="selectTemplate(tpl)">
                            <FileText class="h-4 w-4 text-fg-subtle" />
                            <span class="flex-1 truncate text-sm font-medium text-fg">{{ tpl.name }}</span>
                            <span class="text-2xs uppercase text-fg-subtle">{{ tpl.category }} · {{ tpl.language }}</span>
                        </button>
                    </li>
                    <li v-if="loadingTemplates" class="py-4 text-center text-xs text-fg-subtle">Cargando las plantillas de este número…</li>
                    <li v-else-if="templatesError" class="rounded-lg bg-danger-soft px-3 py-2 text-xs text-danger">{{ templatesError }}</li>
                    <li v-else-if="!templates.length" class="py-4 text-center text-xs text-fg-subtle">Este número no tiene plantillas aprobadas.</li>
                </ul>
            </UiField>

            <div v-else-if="selectedTemplate" class="space-y-3">
                <button type="button" class="inline-flex items-center gap-1 text-xs font-medium text-fg-subtle hover:text-fg" @click="selectedTemplate = null"><ChevronLeft class="h-3.5 w-3.5" /> Cambiar plantilla</button>
                <p class="text-sm font-medium text-fg">{{ selectedTemplate.name }} <span class="text-fg-subtle">({{ form.language }})</span></p>
                <UiField v-for="(param, i) in form.parameters" :key="i" :label="`Variable {{${i + 1}}}`">
                    <UiInput v-model="form.parameters[i]" />
                </UiField>
            </div>

            <UiAlert v-if="form.errors.error" tone="danger">{{ form.errors.error }}</UiAlert>
        </div>
        <template #footer>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton variant="primary" :loading="form.processing" :disabled="!canSubmit" @click="sendTemplate">{{ isPersonal ? 'Enviar mensaje' : 'Iniciar chat' }}</UiButton>
        </template>
    </UiModal>
</template>
