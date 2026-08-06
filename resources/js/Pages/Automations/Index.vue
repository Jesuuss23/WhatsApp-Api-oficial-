<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref, onMounted } from 'vue';

const props = defineProps({
    automations: Array,
    tags: Array,
});

const templates = ref([]);
async function loadTemplates() {
    try {
        const res = await fetch('/api/templates');
        templates.value = await res.json();
    } catch (e) {
        console.error('Error cargando templates', e);
    }
}
onMounted(loadTemplates);

const showModal = ref(false);
const editingAutomation = ref(null);

// Formulario principal con Inertia useForm
const form = useForm({
    name: '',
    tag_ids: [],
    frequency_minutes: 0,
    is_active: true,
    last_message_direction: 'both',
    steps: [
        {
            step_order: 1,
            message_text: '',
            template_name: '',
            language: 'es',
            delay_minutes: 0,
            use_ia_for_message: false,
            ia_prompt: '',
            ia_window_messages: 10,
            stop_on_response: true,
            attachment: null,
            _currentAttachmentPath: null,
        }
    ],
});

// Manejo de Pasos
function addStep() {
    const newOrder = form.steps.length + 1;
    form.steps.push({
        step_order: newOrder,
        message_text: '',
        template_name: '',
        language: 'es',
        delay_minutes: 0,
        use_ia_for_message: false,
        ia_prompt: '',
        ia_window_messages: 10,
        stop_on_response: true,
        attachment: null,
        _currentAttachmentPath: null,
    });
}

function removeStep(index) {
    if (form.steps.length <= 1) {
        alert('Debe haber al menos un paso en la secuencia.');
        return;
    }
    form.steps.splice(index, 1);
    form.steps.forEach((step, i) => {
        step.step_order = i + 1;
    });
}

// Modal Crear
function openCreateModal() {
    editingAutomation.value = null;
    form.reset();
    form.steps = [
        {
            step_order: 1,
            message_text: '',
            template_name: '',
            language: 'es',
            delay_minutes: 0,
            use_ia_for_message: false,
            ia_prompt: '',
            ia_window_messages: 10,
            stop_on_response: true,
            attachment: null,
            _currentAttachmentPath: null,
        }
    ];
    form.tag_ids = [];
    form.frequency_minutes = 0;
    form.last_message_direction = 'both';
    showModal.value = true;
}

// Modal Editar
function openEditModal(automation) {
    editingAutomation.value = automation;
    form.name = automation.name;
    form.tag_ids = Array.isArray(automation.tag_ids) ? automation.tag_ids : [];
    form.frequency_minutes = automation.frequency_minutes || 0;
    form.is_active = automation.is_active;
    form.last_message_direction = automation.last_message_direction || 'both';

    if (automation.steps && automation.steps.length > 0) {
        form.steps = automation.steps.map(step => ({
            step_order: step.step_order,
            message_text: step.message_text || '',
            template_name: step.template_name || '',
            language: step.language || 'es',
            delay_minutes: step.delay_minutes || 0,
            use_ia_for_message: step.use_ia_for_message || false,
            ia_prompt: step.ia_prompt || '',
            ia_window_messages: step.ia_window_messages || 10,
            stop_on_response: step.stop_on_response ?? true,
            attachment: null,
            _currentAttachmentPath: step.attachment_path || null,
        }));
    } else {
        form.steps = [
            {
                step_order: 1,
                message_text: '',
                template_name: '',
                language: 'es',
                delay_minutes: 0,
                use_ia_for_message: false,
                ia_prompt: '',
                ia_window_messages: 10,
                stop_on_response: true,
                attachment: null,
                _currentAttachmentPath: null,
            }
        ];
    }

    showModal.value = true;
}

function closeModal() {
    showModal.value = false;
    editingAutomation.value = null;
}

// Guardar con Inertia de manera nativa y reactiva
function save() {
    if (!form.tag_ids || form.tag_ids.length === 0) {
        alert('Debe seleccionar al menos una etiqueta.');
        return;
    }

    // Transformación para enviar tag_ids como JSON String si es necesario y spoofing de método
    form.transform(data => ({
        ...data,
        tag_ids: JSON.stringify(data.tag_ids),
        _method: editingAutomation.value ? 'put' : 'post',
    }));

    const options = {
        forceFormData: true,
        onSuccess: () => closeModal(),
        onError: (errors) => {
            console.error('Errores recibidos:', errors);
            const mensaje = Object.values(errors).flat().join('\n');
            alert('Error al guardar:\n' + mensaje);
        },
    };

    if (editingAutomation.value) {
        form.post(route('automations.update', editingAutomation.value.id), options);
    } else {
        form.post(route('automations.store'), options);
    }
}

// Eliminar
function deleteAutomation(id) {
    if (confirm('¿Eliminar esta automatización?')) {
        router.delete(route('automations.destroy', id));
    }
}

// Toggle Etiqueta
function toggleTag(tagId) {
    if (!Array.isArray(form.tag_ids)) form.tag_ids = [];
    const index = form.tag_ids.indexOf(tagId);
    if (index > -1) {
        form.tag_ids.splice(index, 1);
    } else {
        form.tag_ids.push(tagId);
    }
}

// Ejecución manual
function runAutomation(id) {
    if (confirm('¿Ejecutar esta automatización ahora?')) {
        router.post(route('automations.run', id));
    }
}
const showResetModal = ref(false);
const resettingAutomation = ref(null);
const resetOption = ref(24); 
const resetPresets = [
    { label: 'Más de 24 horas', hours: 24 },
    { label: 'Más de 7 días', hours: 24 * 7 },
    { label: 'Más de 10 días', hours: 24 * 10 },
    { label: 'Más de 30 días', hours: 24 * 30 },
    { label: 'Más de 1 año', hours: 24 * 365 },
    { label: 'Todos (sin importar antigüedad)', hours: 0 },
];

function openResetModal(automation) {
    resettingAutomation.value = automation;
    resetOption.value = 24;
    showResetModal.value = true;
}

function confirmReset() {
    router.post(route('automations.reset', resettingAutomation.value.id), {
        older_than_hours: resetOption.value,
    }, {
        onSuccess: () => {
            showResetModal.value = false;
        },
    });
}
</script>

<template>
    <Head title="Automatizaciones" />
    <AuthenticatedLayout>
        <div class="py-6">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-4 border-b flex justify-between items-center">
                        <h2 class="text-lg font-semibold">Automatizaciones</h2>
                        <button @click="openCreateModal" class="bg-blue-500 text-white px-4 py-2 rounded text-sm">
                            + Nueva automatización
                        </button>
                    </div>

                    <div class="p-4">
                        <table class="min-w-full text-sm" v-if="automations.length > 0">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2 text-left">Nombre</th>
                                    <th class="px-4 py-2 text-left">Etiquetas</th>
                                    <th class="px-4 py-2 text-left">Pasos</th>
                                    <th class="px-4 py-2 text-left">Frecuencia (min)</th>
                                    <th class="px-4 py-2 text-left">Activo</th>
                                    <th class="px-4 py-2 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="automation in automations" :key="automation.id">
                                    <td class="px-4 py-2 font-medium">{{ automation.name }}</td>
                                    <td class="px-4 py-2">
                                        <span v-for="tagId in automation.tag_ids" :key="tagId"
                                              class="inline-block px-2 py-0.5 bg-gray-200 rounded text-xs mr-1">
                                            {{ tags.find(t => t.id === tagId)?.nombre || 'Tag #' + tagId }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-2">{{ automation.steps_count || automation.steps?.length || 0 }}</td>
                                    <td class="px-4 py-2">{{ automation.frequency_minutes || 'Una vez' }}</td>
                                    <td class="px-4 py-2">
                                        <span :class="automation.is_active ? 'text-green-600' : 'text-red-600'">
                                            {{ automation.is_active ? 'Activo' : 'Inactivo' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        <button @click="openEditModal(automation)" class="text-blue-600 mr-2">Editar</button>
                                        <button @click="deleteAutomation(automation.id)" class="text-red-600 mr-2">Eliminar</button>
                                        <button @click="runAutomation(automation.id)" class="text-green-600">▶️ Ejecutar</button>
                                        <button @click="openResetModal(automation)" class="text-orange-600">🔄 Reiniciar</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <div v-else class="text-center text-gray-500 py-8">
                            No hay automatizaciones configuradas.
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal para crear/editar automatización -->
        <div v-if="showModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
            <div class="bg-white rounded-lg w-full max-w-2xl max-h-[90vh] overflow-y-auto p-6 space-y-5">
                <h3 class="text-lg font-bold">{{ editingAutomation ? 'Editar' : 'Nueva' }} Automatización</h3>

                <!-- Nombre -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Nombre</label>
                    <input v-model="form.name" type="text" class="w-full border rounded px-3 py-2 text-sm" required />
                </div>

                <!-- Etiquetas -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Aplicar a contactos con etiquetas:</label>
                    <div class="max-h-32 overflow-y-auto border rounded p-2 space-y-1">
                        <div v-for="tag in tags" :key="tag.id" class="flex items-center gap-2">
                            <input type="checkbox"
                                   :checked="form.tag_ids && form.tag_ids.includes(tag.id)"
                                   @change="toggleTag(tag.id)"
                                   class="rounded" />
                            <span class="text-sm">{{ tag.nombre }}</span>
                        </div>
                    </div>
                </div>

                <!-- Dirección del último mensaje -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Dirección del último mensaje</label>
                    <select v-model="form.last_message_direction" class="w-full border rounded px-3 py-2 text-sm">
                        <option value="both">Cualquiera (entrante o saliente)</option>
                        <option value="incoming">Solo si el último mensaje fue del cliente</option>
                        <option value="outgoing">Solo si el último mensaje fue del asesor</option>
                    </select>
                </div>

                <!-- Frecuencia -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Frecuencia de ejecución (minutos)</label>
                    <input v-model.number="form.frequency_minutes" type="number" min="0" class="w-full border rounded px-3 py-2 text-sm" placeholder="0 = solo una vez" />
                    <p class="text-xs text-gray-400">0 = ejecutar una sola vez. >0 = repetir cada X minutos.</p>
                </div>

                <!-- Activo -->
                <div class="flex items-center gap-2">
                    <input type="checkbox" v-model="form.is_active" class="rounded" />
                    <span class="text-sm">Activo</span>
                </div>

                <!-- Pasos -->
                <div class="border-t pt-4">
                    <div class="flex justify-between items-center mb-3">
                        <h4 class="font-semibold text-sm">Pasos de la secuencia</h4>
                        <button @click="addStep" class="bg-gray-200 text-xs px-3 py-1 rounded">+ Agregar paso</button>
                    </div>
                    <div v-for="(step, index) in form.steps" :key="index" class="border rounded p-4 mb-3 bg-gray-50 relative">
                        <button @click="removeStep(index)" class="absolute top-2 right-2 text-red-500 text-xs">✕</button>
                        <h5 class="font-bold text-sm mb-2">Paso {{ step.step_order }}</h5>

                        <!-- Mensaje de texto -->
                        <div class="mb-2">
                            <label class="text-xs font-semibold block mb-1">Mensaje de texto</label>
                            <textarea v-model="step.message_text" rows="2" class="w-full border rounded px-2 py-1 text-xs"></textarea>
                        </div>

                        <!-- Adjunto -->
                        <div class="mb-2">
                            <label class="text-xs font-semibold block mb-1">Adjunto (opcional)</label>
                            <div v-if="step._currentAttachmentPath && !step.attachment" class="mb-1 p-1 bg-white border rounded text-xs">
                                <span class="text-gray-600">Archivo actual: {{ step._currentAttachmentPath.split('/').pop() }}</span>
                                <a :href="'/storage/' + step._currentAttachmentPath" target="_blank" class="text-blue-500 underline ml-1">Ver</a>
                            </div>
                            <input type="file" @change="e => step.attachment = e.target.files[0]" class="w-full border rounded px-2 py-1 text-xs" />
                        </div>

                        <!-- Plantilla -->
                        <div class="mb-2">
                            <label class="text-xs font-semibold block mb-1">Plantilla (opcional)</label>
                            <select v-model="step.template_name" class="w-full border rounded px-2 py-1 text-xs">
                                <option value="">No usar plantilla</option>
                                <option v-for="tpl in templates" :key="tpl.id" :value="tpl.name">{{ tpl.name }} ({{ tpl.language }})</option>
                            </select>
                            <input v-model="step.language" type="text" placeholder="Idioma (es)" class="w-full border rounded px-2 py-1 text-xs mt-1" />
                        </div>

                        <!-- Delay -->
                        <div class="mb-2">
                            <label class="text-xs font-semibold block mb-1">Delay (minutos) antes de enviar este paso</label>
                            <input v-model.number="step.delay_minutes" type="number" min="0" class="w-full border rounded px-2 py-1 text-xs" />
                        </div>

                        <!-- IA -->
                        <div class="flex items-center gap-2 mb-2">
                            <input type="checkbox" v-model="step.use_ia_for_message" class="rounded" />
                            <span class="text-xs">Usar IA para generar el mensaje</span>
                        </div>
                        <div v-if="step.use_ia_for_message" class="mb-2">
                            <label class="text-xs font-semibold block mb-1">Prompt personalizado</label>
                            <textarea v-model="step.ia_prompt" rows="2" class="w-full border rounded px-2 py-1 text-xs"
                                      placeholder="Instrucciones para la IA. Si se deja vacío, se usa el prompt global."></textarea>
                            <label class="text-xs font-semibold block mb-1 mt-2">Número de mensajes a analizar</label>
                            <input v-model.number="step.ia_window_messages" type="number" min="1" max="50" class="w-full border rounded px-2 py-1 text-xs" />
                        </div>

                        <!-- Detener si responde -->
                        <div class="flex items-center gap-2">
                            <input type="checkbox" v-model="step.stop_on_response" class="rounded" />
                            <span class="text-xs">Detener secuencia si el cliente responde después de este paso</span>
                        </div>
                    </div>
                </div>

                <!-- Botones -->
                <div class="flex justify-end gap-2 pt-3 border-t">
                    <button @click="closeModal" class="bg-gray-200 px-4 py-2 rounded text-sm">Cancelar</button>
                    <button @click="save" :disabled="form.processing" class="bg-blue-500 text-white px-4 py-2 rounded text-sm">
                        {{ editingAutomation ? 'Actualizar' : 'Crear' }}
                    </button>
                </div>
            </div>
        </div>
        <div v-if="showResetModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
            <div class="bg-white rounded-lg w-full max-w-md p-6 space-y-4">
                <h3 class="text-lg font-bold">Reiniciar secuencia</h3>
                <p class="text-sm text-gray-600">
                    Esto vuelve a hacer elegibles a los clientes que ya terminaron o se detuvieron en
                    "<strong>{{ resettingAutomation?.name }}</strong>", para que reciban la secuencia desde el paso 1
                    en la próxima ejecución.
                </p>

                <div>
                    <label class="text-xs font-semibold block mb-1">Reiniciar a quienes llevan detenidos:</label>
                    <select v-model.number="resetOption" class="w-full border rounded px-3 py-2 text-sm">
                        <option v-for="preset in resetPresets" :key="preset.hours" :value="preset.hours">
                            {{ preset.label }}
                        </option>
                    </select>
                </div>

                <div class="flex justify-end gap-2 pt-2 border-t">
                    <button @click="showResetModal = false" class="bg-gray-200 px-4 py-2 rounded text-sm">Cancelar</button>
                    <button @click="confirmReset" class="bg-orange-500 text-white px-4 py-2 rounded text-sm">Reiniciar</button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>