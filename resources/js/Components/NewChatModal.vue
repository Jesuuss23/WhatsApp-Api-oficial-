<script setup>
import { ref, onMounted } from 'vue';
import { useForm, router } from '@inertiajs/vue3';

const emit = defineEmits(['close']);

const form = useForm({
    phone: '',
    template_name: '',
    language: 'es',
    parameters: [],
});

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
    <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl relative space-y-4">
            <h3 class="text-lg font-bold">📱 Iniciar Chat con Nuevo Cliente</h3>
            
            <!-- Paso 1: Número de teléfono -->
            <div>
                <label class="font-semibold text-sm">Número de WhatsApp (con código de país sin +)</label>
                <input 
                    v-model="form.phone" 
                    type="text" 
                    placeholder="519XXXXXXXX" 
                    class="w-full border rounded-lg p-2 mt-1 text-sm" 
                    required 
                />
                <span v-if="form.errors.phone" class="text-xs text-red-500">{{ form.errors.phone }}</span>
            </div>

            <!-- Paso 2: Seleccionar plantilla -->
            <div v-if="!selectedTemplate">
                <label class="font-semibold text-sm">Seleccionar plantilla</label>
                <div class="max-h-40 overflow-y-auto border rounded-lg mt-1">
                    <div 
                        v-for="tpl in templates" 
                        :key="tpl.id" 
                        @click="selectTemplate(tpl)" 
                        class="p-2 hover:bg-gray-100 cursor-pointer text-sm border-b"
                    >
                        <p class="font-medium">{{ tpl.name }}</p>
                        <p class="text-xs text-gray-500">{{ tpl.category }} - {{ tpl.language }}</p>
                    </div>
                </div>
            </div>

            <!-- Paso 3: Rellenar variables -->
            <div v-else>
                <button @click="selectedTemplate = null" class="text-blue-600 text-sm mb-2">&larr; Cambiar plantilla</button>
                <p class="font-medium text-sm">{{ selectedTemplate.name }} ({{ form.language }})</p>
                <div v-for="(param, i) in form.parameters" :key="i" class="mt-2">
                    <input 
                        v-model="form.parameters[i]" 
                        :placeholder="`Parámetro ${i+1}`" 
                        class="w-full border rounded-lg p-2 text-sm" 
                    />
                </div>
            </div>

            <span v-if="form.errors.error" class="text-xs text-red-500 block">{{ form.errors.error }}</span>

            <!-- Botón enviar -->
            <div class="flex justify-end gap-2 pt-3">
                <button @click="$emit('close')" class="bg-gray-200 px-4 py-2 rounded-lg text-sm">Cancelar</button>
                <button 
                    @click="sendTemplate" 
                    :disabled="form.processing || !form.phone || !form.template_name" 
                    class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50"
                >
                    Iniciar Chat
                </button>
            </div>
        </div>
    </div>
</template>