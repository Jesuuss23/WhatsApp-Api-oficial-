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
        <div class="py-6 bg-gray-50/50 min-h-screen">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                
                <!-- Contenedor Principal -->
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-2xl border border-gray-100">
                    
                    <!-- Encabezado -->
                    <div class="p-5 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white">
                        <div>
                            <h2 class="text-xl font-bold text-gray-900 tracking-tight">Automatizaciones de Mensajes</h2>
                            <p class="text-xs text-gray-500 mt-0.5">Configura secuencias automáticas y flujos de seguimiento por etiquetas</p>
                        </div>
                        <button @click="openCreateModal" 
                                class="inline-flex items-center justify-center bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-semibold px-4 py-2.5 rounded-xl text-sm transition-all shadow-xs gap-2">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                            </svg>
                            <span>Nueva automatización</span>
                        </button>
                    </div>

                    <!-- Listado de Automatizaciones -->
                    <div class="p-4 sm:p-6">
                        
                        <!-- VISTA DE TABLA (Escritorio) -->
                        <div class="hidden md:block overflow-x-auto rounded-xl border border-gray-100" v-if="automations.length > 0">
                            <table class="min-w-full text-xs text-left">
                                <thead class="bg-gray-50/80 text-gray-500 uppercase font-bold tracking-wider border-b border-gray-100">
                                    <tr>
                                        <th class="px-4 py-3.5">Nombre</th>
                                        <th class="px-4 py-3.5">Etiquetas</th>
                                        <th class="px-4 py-3.5">Pasos</th>
                                        <th class="px-4 py-3.5">Frecuencia</th>
                                        <th class="px-4 py-3.5">Estado</th>
                                        <th class="px-4 py-3.5 text-right">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 bg-white">
                                    <tr v-for="automation in automations" :key="automation.id" class="hover:bg-blue-50/20 transition-colors">
                                        <!-- Nombre -->
                                        <td class="px-4 py-3.5 font-bold text-gray-900">
                                            {{ automation.name }}
                                        </td>
                                        
                                        <!-- Etiquetas -->
                                        <td class="px-4 py-3.5">
                                            <div class="flex flex-wrap gap-1">
                                                <span v-for="tagId in automation.tag_ids" :key="tagId"
                                                      class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-medium bg-gray-100 text-gray-700 border border-gray-200">
                                                    🏷️ {{ tags.find(t => t.id === tagId)?.nombre || 'Tag #' + tagId }}
                                                </span>
                                            </div>
                                        </td>
                                        
                                        <!-- Pasos -->
                                        <td class="px-4 py-3.5 font-semibold text-gray-700">
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-lg bg-blue-50 text-blue-700 font-bold">
                                                {{ automation.steps_count || automation.steps?.length || 0 }} pasos
                                            </span>
                                        </td>

                                        <!-- Frecuencia -->
                                        <td class="px-4 py-3.5 text-gray-600">
                                            <span v-if="automation.frequency_minutes > 0" class="font-medium">
                                                ⏱️ Cada {{ automation.frequency_minutes }} min
                                            </span>
                                            <span v-else class="text-gray-400 italic">
                                                Una sola vez
                                            </span>
                                        </td>

                                        <!-- Estado Activo/Inactivo -->
                                        <td class="px-4 py-3.5">
                                            <span :class="[
                                                'inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase tracking-wider',
                                                automation.is_active ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200'
                                            ]">
                                                {{ automation.is_active ? '● Activo' : '○ Inactivo' }}
                                            </span>
                                        </td>

                                        <!-- Botones de Acción -->
                                        <td class="px-4 py-3.5 text-right font-medium">
                                            <div class="flex items-center justify-end gap-1.5">
                                                <button @click="openEditModal(automation)" class="p-1.5 text-gray-600 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition" title="Editar">
                                                    ✏️
                                                </button>
                                                <button @click="runAutomation(automation.id)" class="p-1.5 text-gray-600 hover:text-emerald-600 hover:bg-emerald-50 rounded-lg transition" title="Ejecutar ahora">
                                                    ▶️
                                                </button>
                                                <button @click="openResetModal(automation)" class="p-1.5 text-gray-600 hover:text-amber-600 hover:bg-amber-50 rounded-lg transition" title="Reiniciar secuencia">
                                                    🔄
                                                </button>
                                                <button @click="deleteAutomation(automation.id)" class="p-1.5 text-gray-600 hover:text-red-600 hover:bg-red-50 rounded-lg transition" title="Eliminar">
                                                    🗑️
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- VISTA DE TARJETAS (Móvil) -->
                        <div class="grid grid-cols-1 gap-3 md:hidden" v-if="automations.length > 0">
                            <div v-for="automation in automations" :key="automation.id" class="p-4 bg-white border border-gray-200 rounded-2xl shadow-2xs space-y-3">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <h3 class="font-bold text-gray-900 text-sm">{{ automation.name }}</h3>
                                        <p class="text-xs text-gray-500 mt-0.5">
                                            {{ automation.steps_count || automation.steps?.length || 0 }} pasos configurados
                                        </p>
                                    </div>
                                    <span :class="[
                                        'px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider',
                                        automation.is_active ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200'
                                    ]">
                                        {{ automation.is_active ? 'Activo' : 'Inactivo' }}
                                    </span>
                                </div>

                                <!-- Etiquetas asignadas -->
                                <div class="flex flex-wrap gap-1">
                                    <span v-for="tagId in automation.tag_ids" :key="tagId"
                                          class="px-2 py-0.5 rounded-md text-[10px] font-semibold bg-gray-100 text-gray-700 border border-gray-200">
                                        🏷️ {{ tags.find(t => t.id === tagId)?.nombre || 'Tag #' + tagId }}
                                    </span>
                                </div>

                                <div class="text-xs text-gray-500 border-t pt-2 flex items-center justify-between">
                                    <span>Frecuencia: <strong>{{ automation.frequency_minutes > 0 ? automation.frequency_minutes + ' min' : 'Una sola vez' }}</strong></span>
                                </div>

                                <!-- Botones móviles -->
                                <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                                    <button @click="openEditModal(automation)" class="px-2.5 py-1 text-xs font-bold bg-blue-50 text-blue-600 rounded-lg">Editar</button>
                                    <button @click="runAutomation(automation.id)" class="px-2.5 py-1 text-xs font-bold bg-emerald-50 text-emerald-600 rounded-lg">▶️ Ejecutar</button>
                                    <button @click="openResetModal(automation)" class="px-2.5 py-1 text-xs font-bold bg-amber-50 text-amber-600 rounded-lg">🔄 Reiniciar</button>
                                    <button @click="deleteAutomation(automation.id)" class="px-2.5 py-1 text-xs font-bold bg-red-50 text-red-600 rounded-lg">Eliminar</button>
                                </div>
                            </div>
                        </div>

                        <!-- Estado vació -->
                        <div v-else class="text-center py-12 bg-gray-50/50 rounded-2xl border border-dashed border-gray-200">
                            <span class="text-4xl">⚡</span>
                            <h3 class="text-base font-bold text-gray-900 mt-2">No hay automatizaciones configuradas</h3>
                            <p class="text-xs text-gray-500 max-w-sm mx-auto mt-1">
                                Crea tu primera secuencia para responder o hacer seguimiento automático a tus clientes por etiquetas.
                            </p>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <!-- MODAL CREAR / EDITAR -->
        <div v-if="showModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
            <div class="bg-white rounded-2xl w-full max-w-2xl max-h-[90vh] overflow-y-auto p-5 sm:p-6 space-y-4 shadow-2xl">
                
                <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                    <h3 class="text-base font-bold text-gray-900">
                        {{ editingAutomation ? 'Editar' : 'Nueva' }} Automatización
                    </h3>
                    <button @click="closeModal" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                </div>

                <!-- Nombre -->
                <div>
                    <label class="text-xs font-bold text-gray-700 block mb-1">Nombre de la automatización</label>
                    <input v-model="form.name" type="text" class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 bg-gray-50/50" placeholder="Ej: Seguimiento Venta Clientes Nuevos" required />
                </div>

                <!-- Etiquetas -->
                <div>
                    <label class="text-xs font-bold text-gray-700 block mb-1">Aplicar a contactos con las siguientes etiquetas:</label>
                    <div class="max-h-36 overflow-y-auto border border-gray-200 rounded-xl p-2.5 space-y-1.5 bg-gray-50/30">
                        <div v-for="tag in tags" :key="tag.id" class="flex items-center gap-2">
                            <input type="checkbox"
                                   :checked="form.tag_ids && form.tag_ids.includes(tag.id)"
                                   @change="toggleTag(tag.id)"
                                   class="rounded text-blue-600 focus:ring-blue-500/20" />
                            <span class="h-2.5 w-2.5 rounded-full" :style="{ backgroundColor: tag.color_hex }"></span>
                            <span class="text-xs font-medium text-gray-700">{{ tag.nombre }}</span>
                        </div>
                    </div>
                </div>

                <!-- Dirección del último mensaje -->
                <div>
                    <label class="text-xs font-bold text-gray-700 block mb-1">Dirección del último mensaje</label>
                    <select v-model="form.last_message_direction" class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 bg-gray-50/50">
                        <option value="both">Cualquiera (entrante o saliente)</option>
                        <option value="incoming">Solo si el último mensaje fue del cliente</option>
                        <option value="outgoing">Solo si el último mensaje fue del asesor</option>
                    </select>
                </div>

                <!-- Frecuencia -->
                <div>
                    <label class="text-xs font-bold text-gray-700 block mb-1">Frecuencia de ejecución (minutos)</label>
                    <input v-model.number="form.frequency_minutes" type="number" min="0" class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 bg-gray-50/50" placeholder="0 = solo una vez" />
                    <p class="text-[11px] text-gray-400 mt-1">0 = ejecutar una sola vez. >0 = repetir cada X minutos.</p>
                </div>

                <!-- Activo -->
                <div class="flex items-center gap-2 bg-gray-50 p-2.5 rounded-xl border border-gray-200">
                    <input type="checkbox" v-model="form.is_active" class="rounded text-blue-600" />
                    <span class="text-xs font-bold text-gray-800">Automatización activa</span>
                </div>

                <!-- PASOS DE LA SECUENCIA -->
                <div class="border-t border-gray-100 pt-4">
                    <div class="flex justify-between items-center mb-3">
                        <h4 class="font-bold text-xs text-gray-900 uppercase tracking-wider">Pasos de la secuencia</h4>
                        <button @click="addStep" class="bg-blue-50 hover:bg-blue-100 text-blue-600 text-xs font-bold px-3 py-1.5 rounded-xl transition">+ Agregar paso</button>
                    </div>

                    <div v-for="(step, index) in form.steps" :key="index" class="border border-gray-200 rounded-2xl p-4 mb-3 bg-gray-50/50 relative shadow-2xs">
                        <button @click="removeStep(index)" class="absolute top-3 right-3 text-red-500 hover:text-red-700 text-xs font-bold bg-white p-1 rounded-full border border-gray-200">✕</button>
                        <h5 class="font-bold text-xs text-blue-600 mb-3 uppercase">Paso {{ step.step_order }}</h5>

                        <!-- Mensaje de texto -->
                        <div class="mb-3">
                            <label class="text-xs font-semibold block mb-1 text-gray-700">Mensaje de texto</label>
                            <textarea v-model="step.message_text" rows="2" class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs focus:ring-2 focus:ring-blue-500/20 bg-white" placeholder="Escribe el mensaje de este paso..."></textarea>
                        </div>

                        <!-- Adjunto -->
                        <div class="mb-3">
                            <label class="text-xs font-semibold block mb-1 text-gray-700">Adjunto (opcional)</label>
                            <div v-if="step._currentAttachmentPath && !step.attachment" class="mb-1.5 p-2 bg-white border border-gray-200 rounded-xl text-xs flex items-center justify-between">
                                <span class="text-gray-600 truncate max-w-[200px]">📎 {{ step._currentAttachmentPath.split('/').pop() }}</span>
                                <a :href="'/storage/' + step._currentAttachmentPath" target="_blank" class="text-blue-600 font-bold underline text-xs">Ver</a>
                            </div>
                            <input type="file" @change="e => step.attachment = e.target.files[0]" class="w-full border border-gray-200 rounded-xl px-2 py-1 text-xs bg-white" />
                        </div>

                        <!-- Plantilla -->
                        <div class="mb-3">
                            <label class="text-xs font-semibold block mb-1 text-gray-700">Plantilla / Template (opcional)</label>
                            <select v-model="step.template_name" class="w-full border border-gray-200 rounded-xl px-3 py-1.5 text-xs bg-white">
                                <option value="">No usar plantilla</option>
                                <option v-for="tpl in templates" :key="tpl.id" :value="tpl.name">{{ tpl.name }} ({{ tpl.language }})</option>
                            </select>
                            <input v-model="step.language" type="text" placeholder="Código de idioma (ej: es)" class="w-full border border-gray-200 rounded-xl px-3 py-1.5 text-xs mt-1.5 bg-white" />
                        </div>

                        <!-- Delay -->
                        <div class="mb-3">
                            <label class="text-xs font-semibold block mb-1 text-gray-700">Delay (minutos) antes de enviar este paso</label>
                            <input v-model.number="step.delay_minutes" type="number" min="0" class="w-full border border-gray-200 rounded-xl px-3 py-1.5 text-xs bg-white" />
                        </div>

                        <!-- IA -->
                        <div class="flex items-center gap-2 mb-2">
                            <input type="checkbox" v-model="step.use_ia_for_message" class="rounded text-blue-600" />
                            <span class="text-xs font-semibold text-gray-700">Usar IA para generar el mensaje</span>
                        </div>
                        <div v-if="step.use_ia_for_message" class="mb-3 bg-white p-3 rounded-xl border border-gray-200 space-y-2">
                            <div>
                                <label class="text-[11px] font-semibold block text-gray-600 mb-1">Prompt personalizado</label>
                                <textarea v-model="step.ia_prompt" rows="2" class="w-full border border-gray-200 rounded-lg px-2.5 py-1.5 text-xs" placeholder="Instrucciones para la IA..."></textarea>
                            </div>
                            <div>
                                <label class="text-[11px] font-semibold block text-gray-600 mb-1">Número de mensajes a analizar</label>
                                <input v-model.number="step.ia_window_messages" type="number" min="1" max="50" class="w-full border border-gray-200 rounded-lg px-2.5 py-1.5 text-xs" />
                            </div>
                        </div>

                        <!-- Detener si responde -->
                        <div class="flex items-center gap-2 border-t border-gray-200/60 pt-2">
                            <input type="checkbox" v-model="step.stop_on_response" class="rounded text-blue-600" />
                            <span class="text-xs text-gray-600">Detener secuencia si el cliente responde después de este paso</span>
                        </div>
                    </div>
                </div>

                <!-- Botones modal -->
                <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                    <button @click="closeModal" class="bg-gray-100 hover:bg-gray-200 px-4 py-2 rounded-xl text-xs font-bold text-gray-700">Cancelar</button>
                    <button @click="save" :disabled="form.processing" class="bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white px-4 py-2 rounded-xl text-xs font-bold disabled:opacity-50 transition shadow-xs">
                        {{ editingAutomation ? 'Actualizar' : 'Crear' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- MODAL REINICIAR SECUENCIA -->
        <div v-if="showResetModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
            <div class="bg-white rounded-2xl w-full max-w-md p-5 sm:p-6 space-y-4 shadow-2xl">
                <h3 class="text-base font-bold text-gray-900">Reiniciar secuencia</h3>
                <p class="text-xs text-gray-600 leading-relaxed">
                    Esto vuelve a hacer elegibles a los clientes que ya terminaron o se detuvieron en
                    "<strong>{{ resettingAutomation?.name }}</strong>", para que reciban la secuencia desde el paso 1 en la próxima ejecución.
                </p>

                <div>
                    <label class="text-xs font-bold text-gray-700 block mb-1">Reiniciar a quienes llevan detenidos:</label>
                    <select v-model.number="resetOption" class="w-full border border-gray-200 rounded-xl px-3 py-2 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20">
                        <option v-for="preset in resetPresets" :key="preset.hours" :value="preset.hours">
                            {{ preset.label }}
                        </option>
                    </select>
                </div>

                <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
                    <button @click="showResetModal = false" class="bg-gray-100 hover:bg-gray-200 px-4 py-2 rounded-xl text-xs font-bold text-gray-700">Cancelar</button>
                    <button @click="confirmReset" class="bg-amber-500 hover:bg-amber-600 text-white px-4 py-2 rounded-xl text-xs font-bold transition shadow-xs">Reiniciar</button>
                </div>
            </div>
        </div>

    </AuthenticatedLayout>
</template>