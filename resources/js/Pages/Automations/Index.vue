<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref, onMounted } from 'vue';
const currentAttachmentPath = ref(null);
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

// Estado del modal
const showModal = ref(false);
const editingAutomation = ref(null);

// Formulario reactivo
const form = useForm({
    name: '',
    tag_ids: [],
    message_text: '',
    template_name: '',
    language: 'es',
    delay_minutes: 0,
    use_ia_for_message: false,
    ia_prompt: '',
    ia_window_messages: 10,
    is_active: true,
    frequency_minutes: 0,
    last_message_direction: 'both',
    attachment: null,
    
});

// Abrir modal para crear
function openCreateModal() {
    editingAutomation.value = null;
    currentAttachmentPath.value = null;
    form.reset();
    form.tag_ids = [];
    form.ia_prompt = '';
    form.frequency_minutes = 0;
    form.last_message_direction = 'both';
    form.attachment = null;
    showModal.value = true;
}

// Abrir modal para editar
function openEditModal(automation) {
    editingAutomation.value = automation;
    currentAttachmentPath.value = automation.attachment_path || null;
    form.name = automation.name;
    form.tag_ids = Array.isArray(automation.tag_ids) ? automation.tag_ids : [];
    form.message_text = automation.message_text || '';
    form.template_name = automation.template_name || '';
    form.language = automation.language || 'es';
    form.delay_minutes = automation.delay_minutes || 0;
    form.use_ia_for_message = automation.use_ia_for_message || false;
    form.ia_prompt = automation.ia_prompt || '';
    form.ia_window_messages = automation.ia_window_messages || 10;
    form.is_active = automation.is_active;
    form.frequency_minutes = automation.frequency_minutes || 0;
    form.last_message_direction = automation.last_message_direction || 'both';
    form.attachment = null;
    showModal.value = true;
}

// Cerrar modal
function closeModal() {
    showModal.value = false;
    editingAutomation.value = null;
}

// Guardar (crear o actualizar)
function save() {
    if (!form.tag_ids || form.tag_ids.length === 0) {
        alert('Debe seleccionar al menos una etiqueta.');
        return;
    }

    // Transformación limpia de datos para enviar multipart/form-data
    form.transform(data => ({
        ...data,
        tag_ids: JSON.stringify(data.tag_ids), // Se convierte a JSON string para enviarlo en FormData
        _method: editingAutomation.value ? 'put' : 'post', // Spoofing para Inertia/Laravel
    }));

    const options = {
        forceFormData: true, // Forzar Multipart Form Data siempre que haya o no adjunto
        onSuccess: () => closeModal(),
        onError: (errors) => {
            console.error('Errores recibidos:', errors);
            const mensaje = Object.values(errors).flat().join('\n');
            alert('Error al guardar:\n' + mensaje);
        },
    };

    if (editingAutomation.value) {
        // Usamos .post en lugar de .put debido a la subida de archivos (usando _method: 'put')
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

// Alternar etiqueta en el array
function toggleTag(tagId) {
    if (!Array.isArray(form.tag_ids)) form.tag_ids = [];
    const index = form.tag_ids.indexOf(tagId);
    if (index > -1) {
        form.tag_ids.splice(index, 1);
    } else {
        form.tag_ids.push(tagId);
    }
}
function runAutomation(id) {
    if (confirm('¿Ejecutar esta automatización ahora?')) {
        router.post(route('automations.run', id));
    }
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
                                    <th class="px-4 py-2 text-left">Frecuencia (min)</th>
                                    <th class="px-4 py-2 text-left">IA</th>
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
                                    <td class="px-4 py-2">{{ automation.frequency_minutes || 'Una vez' }}</td>
                                    <td class="px-4 py-2">{{ automation.use_ia_for_message ? 'Sí' : 'No' }}</td>
                                    <td class="px-4 py-2">
                                        <span :class="automation.is_active ? 'text-green-600' : 'text-red-600'">
                                            {{ automation.is_active ? 'Activo' : 'Inactivo' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        <button @click="openEditModal(automation)" class="text-blue-600 mr-2">Editar</button>
                                        <button @click="deleteAutomation(automation.id)" class="text-red-600">Eliminar</button>
                                        <button @click="runAutomation(automation.id)" class="text-green-600 mr-2">▶️ Ejecutar</button>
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
            <div class="bg-white rounded-lg w-full max-w-lg max-h-[90vh] overflow-y-auto p-6 space-y-5">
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

                <!-- Mensaje de texto -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Mensaje de texto (para clientes con última actividad < 24h)</label>
                    <textarea v-model="form.message_text" rows="3" class="w-full border rounded px-3 py-2 text-sm"
                              placeholder="Escribe el mensaje que se enviará..."></textarea>
                </div>
                <!-- Adjuntar archivo (opcional) -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Adjuntar archivo (opcional)</label>
                    
                    <!-- Muestra información si YA existe un archivo subido -->
                    <div v-if="currentAttachmentPath && !form.attachment" class="mb-2 p-2 bg-gray-50 border rounded flex items-center justify-between text-xs">
                        <span class="text-gray-600 truncate max-w-[200px]">
                            📄 Archivo actual: {{ currentAttachmentPath.split('/').pop() }}
                        </span>
                        <a :href="'/storage/' + currentAttachmentPath" target="_blank" class="text-blue-500 underline font-medium ml-2">
                            Ver / Descargar
                        </a>
                    </div>

                    <input type="file" @change="form.attachment = $event.target.files[0]" class="w-full border rounded px-3 py-2 text-sm" />
                    <p v-if="currentAttachmentPath" class="text-[10px] text-gray-400 mt-1">
                        Selecciona un nuevo archivo solo si deseas reemplazar el actual.
                    </p>
                </div>
                <!-- Plantilla (dinámica) -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Plantilla (para clientes con última actividad > 24h)</label>
                    <select v-model="form.template_name" class="w-full border rounded px-3 py-2 text-sm">
                        <option value="">No usar plantilla</option>
                        <option v-for="tpl in templates" :key="tpl.id" :value="tpl.name">
                            {{ tpl.name }} ({{ tpl.language }})
                        </option>
                    </select>
                    <input v-model="form.language" type="text" placeholder="Idioma (es)" class="w-full border rounded px-3 py-2 text-sm mt-1" />
                </div>
                <div>
                    <label class="text-xs font-semibold block mb-1">Dirección del último mensaje</label>
                    <select v-model="form.last_message_direction" class="w-full border rounded px-3 py-2 text-sm">
                        <option value="both">Cualquiera (entrante o saliente)</option>
                        <option value="incoming">Solo si el último mensaje fue del cliente</option>
                        <option value="outgoing">Solo si el último mensaje fue del asesor</option>
                    </select>
                </div>
                <!-- Delay -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Delay (minutos) antes de enviar</label>
                    <input v-model.number="form.delay_minutes" type="number" min="0" class="w-full border rounded px-3 py-2 text-sm" />
                </div>

                <!-- Frecuencia -->
                <div>
                    <label class="text-xs font-semibold block mb-1">Frecuencia de ejecución (minutos)</label>
                    <input v-model.number="form.frequency_minutes" type="number" min="0" class="w-full border rounded px-3 py-2 text-sm" placeholder="0 = solo una vez" />
                    <p class="text-xs text-gray-400">0 = ejecutar una sola vez. >0 = repetir cada X minutos.</p>
                </div>

                <!-- IA -->
                <div class="flex items-center gap-2">
                    <input type="checkbox" v-model="form.use_ia_for_message" class="rounded" />
                    <span class="text-sm">Usar IA para generar el mensaje</span>
                </div>
                <div v-if="form.use_ia_for_message">
                    <label class="text-xs font-semibold block mb-1">Prompt personalizado</label>
                    <textarea v-model="form.ia_prompt" rows="3" class="w-full border rounded px-3 py-2 text-sm"
                            placeholder="Instrucciones para la IA. Si se deja vacío, se usa el prompt global."></textarea>
                    <label class="text-xs font-semibold block mb-1 mt-2">Número de mensajes a analizar</label>
                    <input v-model.number="form.ia_window_messages" type="number" min="1" max="50" class="w-full border rounded px-3 py-2 text-sm" />
                </div>

                <!-- Activo -->
                <div class="flex items-center gap-2">
                    <input type="checkbox" v-model="form.is_active" class="rounded" />
                    <span class="text-sm">Activo</span>
                </div>

                <!-- Botones -->
                <div class="flex justify-end gap-2 pt-3 border-t">
                    <button @click="closeModal" class="bg-gray-200 px-4 py-2 rounded text-sm">Cancelar</button>
                    <button @click="save" :disabled="form.processing" class="bg-blue-500 text-white px-4 py-2 rounded text-sm">
                        <span v-if="form.processing">Guardando...</span>
                        <span v-else>{{ editingAutomation ? 'Actualizar' : 'Crear' }}</span>
                    </button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>