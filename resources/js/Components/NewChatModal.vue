<script setup>
import { ref, onMounted } from 'vue';
import { useForm, router } from '@inertiajs/vue3';
import { ChevronLeft, FileText, Phone } from 'lucide-vue-next';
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
});
const { lines, multi: multiLine } = useLines();
form.whatsapp_account_id = multiLine.value ? (lines.value.find((l) => l.is_default) ?? lines.value[0]).id : null;

const templates = ref([]);
const selectedTemplate = ref(null);

onMounted(async () => {
    try {
        const res = await fetch('/api/templates'); // O la ruta de tus plantillas
        templates.value = await res.json();
    } catch (e) {
        console.error('Error al cargar plantillas', e);
    }
});

const selectTemplate = (tpl) => {
    selectedTemplate.value = tpl;
    form.template_name = tpl.name;
    form.language = tpl.language; 
    
    const matches = tpl.components?.find(c => c.type === 'BODY')?.text?.match(/\{\{\d+\}\}/g) || [];
    form.parameters = matches.map(() => '');
};

const sendTemplate = () => {
    form.post(route('chat.new-conversation'), {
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
    <UiModal title="Nuevo chat" description="WhatsApp exige empezar con una plantilla aprobada." size="md" @close="emit('close')">
        <div class="space-y-4">
            <UiField label="Número de WhatsApp" hint="Con código de país y sin +, por ejemplo 51987654321." :error="form.errors.phone">
                <UiInput v-model="form.phone" :icon="Phone" inputmode="tel" placeholder="51987654321" autofocus />
            </UiField>

            <UiField v-if="multiLine" label="Escribir desde" hint="El chat seguirá por este número." :error="form.errors.whatsapp_account_id">
                <UiSelect v-model="form.whatsapp_account_id">
                    <option v-for="l in lines" :key="l.id" :value="l.id">{{ l.label }}</option>
                </UiSelect>
            </UiField>

            <UiField v-if="!selectedTemplate" label="Plantilla">
                <ul class="max-h-56 space-y-1.5 overflow-y-auto">
                    <li v-for="tpl in templates" :key="tpl.id">
                        <button type="button" class="flex w-full items-center gap-3 rounded-lg border border-line px-3 py-2 text-left hover:border-primary hover:bg-primary-soft/40" @click="selectTemplate(tpl)">
                            <FileText class="h-4 w-4 text-fg-subtle" />
                            <span class="flex-1 truncate text-sm font-medium text-fg">{{ tpl.name }}</span>
                            <span class="text-2xs uppercase text-fg-subtle">{{ tpl.category }} · {{ tpl.language }}</span>
                        </button>
                    </li>
                    <li v-if="!templates.length" class="py-4 text-center text-xs text-fg-subtle">No hay plantillas aprobadas.</li>
                </ul>
            </UiField>

            <div v-else class="space-y-3">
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
            <UiButton variant="primary" :loading="form.processing" :disabled="!form.phone || !form.template_name" @click="sendTemplate">Iniciar chat</UiButton>
        </template>
    </UiModal>
</template>
