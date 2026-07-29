<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { ref } from 'vue';
import { useForm, Link, router } from '@inertiajs/vue3';
const editingPaymentId = ref(null);

function openEditPayment(method) {
    editingPaymentId.value = method.id;
    paymentForm.type = method.type;
    paymentForm.title = method.title;
    paymentForm.account_number = method.account_number;
    paymentForm.account_holder = method.account_holder;
    paymentForm.qr_image = null; 
}

function updatePaymentMethod() {
    paymentForm.put(route('ai-settings.payment-methods.update', editingPaymentId.value), {
        onSuccess: () => {
            editingPaymentId.value = null;
            paymentForm.reset();
        }
    });
}

function deletePaymentMethod(id) {
    if (confirm('¿Eliminar método de pago?')) {
        router.delete(route('ai-settings.payment-methods.destroy', id));
    }
}
const props = defineProps({
    settings: Object,
    paymentMethods: Array,
    deliveryZones: Array,
});

const activeTab = ref('personality');

// Formulario de Identidad y Reglas
const settingsForm = useForm({
    bot_name: props.settings?.bot_name || 'DonguBot',
    bot_role: props.settings?.bot_role || 'Asesor de Ventas',
    tone: props.settings?.tone || 'amigable',
    system_prompt: props.settings?.system_prompt || '',
    is_global_active: props.settings?.is_global_active ?? true,
    read_audio_enabled: props.settings?.read_audio_enabled ?? true,
    read_images_enabled: props.settings?.read_images_enabled ?? true,
});

// Formulario de Método de Pago (Yape/Plin/Cuentas)
const paymentForm = useForm({
    type: 'yape',
    title: '',
    account_number: '',
    account_holder: '',
    qr_image: null,
});

// Formulario de Zona de Delivery
const zoneForm = useForm({
    zone_name: '',
    districts_raw: '',
    cost: 0,
    free_shipping_min_amount: null,
    estimated_time: '24 a 48 horas',
});

const saveSettings = () => {
    settingsForm.post(route('ai-settings.update'));
};

const savePaymentMethod = () => {
    paymentForm.post(route('ai-settings.payment-methods.store'), {
        onSuccess: () => paymentForm.reset(),
    });
};

const saveDeliveryZone = () => {
    const districtsArray = zoneForm.districts_raw.split(',').map(d => d.trim()).filter(Boolean);
    
    zoneForm.transform(data => ({
        ...data,
        districts: districtsArray
    })).post(route('ai-settings.delivery-zones.store'), {
        onSuccess: () => zoneForm.reset(),
    });
};
function togglePaymentActive(method) {
    router.put(route('ai-settings.payment-methods.update', method.id), {
        is_active: !method.is_active,
    }, {
        onSuccess: () => {
            method.is_active = !method.is_active;
        }
    });
}
</script>

<template>
    <AuthenticatedLayout>
    <div class="p-6 max-w-6xl mx-auto space-y-6">
        <div class="flex justify-between items-center border-b pb-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-800">⚙️ Configuración de IA y Parámetros Comerciales</h1>
                <p class="text-xs text-gray-500">Gestiona la personalidad del bot, lectura multimodal, métodos de pago y tarifario de envíos.</p>
            </div>
            
            <!-- Switch Global IA -->
            <div class="flex items-center gap-3 bg-white px-4 py-2 rounded-xl shadow-sm border">
                <span class="text-xs font-bold text-gray-700">IA Global:</span>
                <button 
                    @click="settingsForm.is_global_active = !settingsForm.is_global_active; saveSettings();"
                    :class="settingsForm.is_global_active ? 'bg-green-500' : 'bg-gray-300'"
                    class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors"
                >
                    <span :class="settingsForm.is_global_active ? 'translate-x-6' : 'translate-x-1'" class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform" />
                </button>
            </div>
        </div>

        <!-- Pestañas de Navegación -->
        <div class="flex space-x-2 border-b text-sm font-semibold">
            <button @click="activeTab = 'personality'" :class="activeTab === 'personality' ? 'border-b-2 border-green-600 text-green-600' : 'text-gray-500'" class="pb-3 px-4">🤖 Personalidad y Prompt</button>
            <button @click="activeTab = 'multimodal'" :class="activeTab === 'multimodal' ? 'border-b-2 border-green-600 text-green-600' : 'text-gray-500'" class="pb-3 px-4">📸 Audios e Imágenes</button>
            <button @click="activeTab = 'payments'" :class="activeTab === 'payments' ? 'border-b-2 border-green-600 text-green-600' : 'text-gray-500'" class="pb-3 px-4">💳 Métodos de Pago (Yape/Cuentas)</button>
            <button @click="activeTab = 'delivery'" :class="activeTab === 'delivery' ? 'border-b-2 border-green-600 text-green-600' : 'text-gray-500'" class="pb-3 px-4">🚚 Zonas de Delivery</button>
        </div>

        <!-- TAB 1: Personalidad -->
        <div v-if="activeTab === 'personality'" class="bg-white p-6 rounded-xl shadow-sm border space-y-4">
            <div class="grid grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-bold text-gray-700">Nombre del Bot</label>
                    <input v-model="settingsForm.bot_name" type="text" class="w-full border rounded-lg p-2 text-xs mt-1" />
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700">Rol</label>
                    <input v-model="settingsForm.bot_role" type="text" class="w-full border rounded-lg p-2 text-xs mt-1" />
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700">Tono</label>
                    <select v-model="settingsForm.tone" class="w-full border rounded-lg p-2 text-xs mt-1">
                        <option value="amigable">Amigable y Cercano</option>
                        <option value="formal">Profesional y Formal</option>
                        <option value="vendedor">Persuasivo / Enfocado a Cierre</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700">Prompt Principal del Sistema (Instrucciones de Negocio)</label>
                <textarea v-model="settingsForm.system_prompt" rows="6" class="w-full border rounded-lg p-3 text-xs mt-1 font-mono" placeholder="Instrucciones para la IA..."></textarea>
            </div>

            <button @click="saveSettings" class="bg-green-600 text-white font-bold px-4 py-2 rounded-lg text-xs hover:bg-green-700">Guardar Cambios</button>
        </div>

        <!-- TAB 2: Lectura Multimodal (Audios e Imágenes) -->
        <div v-if="activeTab === 'multimodal'" class="bg-white p-6 rounded-xl shadow-sm border space-y-4">
            <h3 class="font-bold text-sm text-gray-800">Capacidades Multimodales de la IA</h3>
            <div class="space-y-3">
                <label class="flex items-center gap-3">
                    <input type="checkbox" v-model="settingsForm.read_audio_enabled" @change="saveSettings" class="rounded text-green-600" />
                    <span class="text-xs font-semibold text-gray-700">🎙️ Permitir lectura y transcripción automática de Audios/Notas de Voz de clientes</span>
                </label>
                <label class="flex items-center gap-3">
                    <input type="checkbox" v-model="settingsForm.read_images_enabled" @change="saveSettings" class="rounded text-green-600" />
                    <span class="text-xs font-semibold text-gray-700">📸 Permitir lectura de imágenes con Visión (Comprobantes de Yape/Plin, fotos de catálogo y productos)</span>
                </label>
            </div>
        </div>

        <!-- TAB 3: Métodos de Pago -->
        <div v-if="activeTab === 'payments'" class="space-y-6">
           <form @submit.prevent="editingPaymentId ? updatePaymentMethod() : savePaymentMethod()" class="bg-white p-4 rounded-xl border shadow-sm grid grid-cols-4 gap-3 text-xs">
                <div>
                    <label class="font-bold text-gray-700">Tipo</label>
                    <select v-model="paymentForm.type" class="w-full border rounded p-2 mt-1">
                        <option value="yape">Yape</option>
                        <option value="plin">Plin</option>
                        <option value="bcp">BCP</option>
                        <option value="bbva">BBVA</option>
                        <option value="interbank">Interbank</option>
                    </select>
                </div>
                <div>
                    <label class="font-bold text-gray-700">Título Identificador</label>
                    <input v-model="paymentForm.title" type="text" class="w-full border rounded p-2 mt-1" placeholder="Ej: Yape Oficial Donguando" required />
                </div>
                <div>
                    <label class="font-bold text-gray-700">Número de Celular / Cuenta</label>
                    <input v-model="paymentForm.account_number" type="text" class="w-full border rounded p-2 mt-1" placeholder="987654321" />
                </div>
                <div>
                     <label class="font-bold text-gray-700">Imagen QR (opcional)</label>
                    <input 
                        type="file" 
                        accept="image/*" 
                        @input="paymentForm.qr_image = $event.target.files[0]" 
                        class="w-full border rounded p-2 mt-1 text-xs" 
                    />
                </div> 
                    <div class="flex items-end">
        <button type="submit" class="w-full bg-green-600 text-white font-bold p-2 rounded hover:bg-green-700">
            {{ editingPaymentId ? 'Actualizar' : '➕ Agregar Pago' }}
        </button>
    </div>              
            </form>

            <div class="bg-white rounded-xl border p-4">
                <h4 class="font-bold text-xs text-gray-700 mb-3">Métodos Registrados para la IA</h4>
                <div class="grid grid-cols-3 gap-3 text-xs">
                <div v-for="method in paymentMethods" :key="method.id" class="border p-3 rounded-lg bg-gray-50 flex flex-col justify-between">
                    <div>
                        <span class="font-bold uppercase text-green-700">{{ method.type }}</span>
                        <p class="font-semibold mt-1">{{ method.title }}</p>
                        <p class="text-gray-500 font-mono">{{ method.account_number }}</p>
                        <div v-if="method.qr_image" class="mt-1">
                            <img :src="'/storage/' + method.qr_image" class="h-16 object-contain rounded border" />
                        </div>
                    </div>
                    
                    <!-- Fila de acciones: Editar + Toggle Activar/Desactivar -->
                    <div class="flex items-center justify-between mt-3 gap-2">
                        <button @click="openEditPayment(method)" class="text-xs bg-blue-100 text-blue-700 px-2 py-1 rounded">✏️ Editar</button>
                        
                        <label class="flex items-center gap-1 cursor-pointer">
                            <span class="text-xs text-gray-500">{{ method.is_active ? 'Activo' : 'Inactivo' }}</span>
                            <button 
                                @click="togglePaymentActive(method)"
                                :class="method.is_active ? 'bg-green-500' : 'bg-gray-300'"
                                class="relative inline-flex h-5 w-10 items-center rounded-full transition-colors"
                            >
                                <span :class="method.is_active ? 'translate-x-6' : 'translate-x-1'" class="inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform"></span>
                            </button>
                        </label>
                    </div>
                </div>
                </div>
            </div>
        </div>

        <!-- TAB 4: Zonas de Delivery -->
        <div v-if="activeTab === 'delivery'" class="space-y-6">
            <form @submit.prevent="saveDeliveryZone" class="bg-white p-4 rounded-xl border shadow-sm grid grid-cols-4 gap-3 text-xs">
                <div>
                    <label class="font-bold text-gray-700">Nombre de Zona</label>
                    <input v-model="zoneForm.zone_name" type="text" class="w-full border rounded p-2 mt-1" placeholder="Ej: Cono Este" required />
                </div>
                <div>
                    <label class="font-bold text-gray-700">Distritos (separados por coma)</label>
                    <input v-model="zoneForm.districts_raw" type="text" class="w-full border rounded p-2 mt-1" placeholder="SJL, Ate, Santa Anita" required />
                </div>
                <div>
                    <label class="font-bold text-gray-700">Costo Envío (S/)</label>
                    <input v-model.number="zoneForm.cost" type="number" step="0.50" class="w-full border rounded p-2 mt-1" required />
                </div>
                <div class="flex items-end">
                    <button type="submit" class="w-full bg-green-600 text-white font-bold p-2 rounded hover:bg-green-700">➕ Agregar Zona</button>
                </div>
            </form>

            <div class="bg-white rounded-xl border p-4">
                <h4 class="font-bold text-xs text-gray-700 mb-3">Tarifario de Delivery Activo</h4>
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr class="border-b bg-gray-50">
                            <th class="p-2">Zona</th>
                            <th class="p-2">Distritos Incluidos</th>
                            <th class="p-2">Costo (S/)</th>
                            <th class="p-2">Tiempo Estimado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="zone in deliveryZones" :key="zone.id" class="border-b">
                            <td class="p-2 font-bold">{{ zone.zone_name }}</td>
                            <td class="p-2 text-gray-600">{{ zone.districts ? zone.districts.join(', ') : '' }}</td>
                            <td class="p-2 font-bold text-green-600">S/ {{ zone.cost }}</td>
                            <td class="p-2 text-gray-500">{{ zone.estimated_time }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    </AuthenticatedLayout>
</template>