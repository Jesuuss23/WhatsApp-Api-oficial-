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
        <div class="p-4 sm:p-6 max-w-6xl mx-auto space-y-6 bg-gray-50/50 min-h-screen">
            
            <!-- Encabezado Principal -->
            <div class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h1 class="text-xl font-bold text-gray-900 tracking-tight flex items-center gap-2">
                        <span>⚙️</span> Configuración de IA y Comercio
                    </h1>
                    <p class="text-xs text-gray-500 mt-0.5">Gestiona la personalidad del bot, lectura multimodal, métodos de pago y tarifario de envíos</p>
                </div>
                
                <!-- Switch Global IA -->
                <div class="flex items-center justify-between sm:justify-end gap-3 bg-gray-50 px-4 py-2 rounded-xl border border-gray-200/80">
                    <span class="text-xs font-bold text-gray-700">IA Global:</span>
                    <button 
                        type="button"
                        @click="settingsForm.is_global_active = !settingsForm.is_global_active; saveSettings();"
                        :class="[
                            'relative inline-flex h-6 w-11 items-center rounded-full transition-colors duration-200 ease-in-out p-0.5',
                            settingsForm.is_global_active ? 'bg-emerald-600' : 'bg-gray-300'
                        ]"
                    >
                        <span :class="[
                            'inline-block h-5 w-5 transform rounded-full bg-white shadow-md transition duration-200 ease-in-out',
                            settingsForm.is_global_active ? 'translate-x-5' : 'translate-x-0'
                        ]" />
                    </button>
                </div>
            </div>

            <!-- Pestañas de Navegación (Navegación horizontal fluida) -->
            <div class="bg-white p-1.5 rounded-2xl border border-gray-100 shadow-2xs overflow-x-auto scrollbar-none">
                <div class="flex space-x-1 min-w-max text-xs font-bold">
                    <button @click="activeTab = 'personality'" 
                            :class="['px-4 py-2.5 rounded-xl transition-all flex items-center gap-2', activeTab === 'personality' ? 'bg-blue-600 text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-50']">
                        <span>🤖</span> <span>Personalidad y Prompt</span>
                    </button>
                    <button @click="activeTab = 'multimodal'" 
                            :class="['px-4 py-2.5 rounded-xl transition-all flex items-center gap-2', activeTab === 'multimodal' ? 'bg-blue-600 text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-50']">
                        <span>📸</span> <span>Audios e Imágenes</span>
                    </button>
                    <button @click="activeTab = 'payments'" 
                            :class="['px-4 py-2.5 rounded-xl transition-all flex items-center gap-2', activeTab === 'payments' ? 'bg-blue-600 text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-50']">
                        <span>💳</span> <span>Métodos de Pago</span>
                    </button>
                    <button @click="activeTab = 'delivery'" 
                            :class="['px-4 py-2.5 rounded-xl transition-all flex items-center gap-2', activeTab === 'delivery' ? 'bg-blue-600 text-white shadow-2xs' : 'text-gray-600 hover:bg-gray-50']">
                        <span>🚚</span> <span>Zonas de Delivery</span>
                    </button>
                </div>
            </div>

            <!-- TAB 1: Personalidad -->
            <div v-if="activeTab === 'personality'" class="bg-white p-5 sm:p-6 rounded-2xl border border-gray-100 shadow-2xs space-y-5">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 mb-1">Nombre del Bot</label>
                        <input v-model="settingsForm.bot_name" type="text" class="w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" placeholder="Ej: Don Guando Bot" />
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 mb-1">Rol del Asistente</label>
                        <input v-model="settingsForm.bot_role" type="text" class="w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500" placeholder="Ej: Asesor de Ventas" />
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-700 mb-1">Tono de Conversación</label>
                        <select v-model="settingsForm.tone" class="w-full border border-gray-200 rounded-xl p-2.5 text-xs bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500">
                            <option value="amigable">Amigable y Cercano</option>
                            <option value="formal">Profesional y Formal</option>
                            <option value="vendedor">Persuasivo / Enfocado a Cierre</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Prompt Principal del Sistema (Instrucciones de Negocio)</label>
                    <textarea v-model="settingsForm.system_prompt" rows="7" class="w-full border border-gray-200 rounded-xl p-3 text-xs font-mono bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 leading-relaxed" placeholder="Escribe aquí las reglas principales, precios y FAQs que debe seguir la IA..."></textarea>
                </div>

                <div class="flex justify-end">
                    <button @click="saveSettings" class="bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold px-5 py-2.5 rounded-xl text-xs transition-all shadow-2xs">
                        Guardar Cambios
                    </button>
                </div>
            </div>

            <!-- TAB 2: Lectura Multimodal (Audios e Imágenes) -->
            <div v-if="activeTab === 'multimodal'" class="bg-white p-5 sm:p-6 rounded-2xl border border-gray-100 shadow-2xs space-y-4">
                <h3 class="font-bold text-sm text-gray-900 border-b border-gray-100 pb-2">Capacidades Multimodales de la IA</h3>
                
                <div class="space-y-3">
                    <label class="flex items-center gap-3 p-3 bg-gray-50/60 rounded-xl border border-gray-200/80 cursor-pointer hover:bg-blue-50/30 transition-colors">
                        <input type="checkbox" v-model="settingsForm.read_audio_enabled" @change="saveSettings" class="rounded text-blue-600 focus:ring-blue-500/20 h-4 w-4" />
                        <div>
                            <span class="text-xs font-bold text-gray-800 block">🎙️ Lectura y Transcripción Automática de Audios</span>
                            <span class="text-[11px] text-gray-500">Permite que el bot escuche y entienda las notas de voz enviadas por los clientes.</span>
                        </div>
                    </label>

                    <label class="flex items-center gap-3 p-3 bg-gray-50/60 rounded-xl border border-gray-200/80 cursor-pointer hover:bg-blue-50/30 transition-colors">
                        <input type="checkbox" v-model="settingsForm.read_images_enabled" @change="saveSettings" class="rounded text-blue-600 focus:ring-blue-500/20 h-4 w-4" />
                        <div>
                            <span class="text-xs font-bold text-gray-800 block">📸 Visión Artificial para Lectura de Imágenes</span>
                            <span class="text-[11px] text-gray-500">Permite analizar comprobantes de pago (Yape/Plin/Bancos) y fotos de productos.</span>
                        </div>
                    </label>
                </div>
            </div>

            <!-- TAB 3: Métodos de Pago -->
            <div v-if="activeTab === 'payments'" class="space-y-6">
                <!-- Formulario -->
                <form @submit.prevent="editingPaymentId ? updatePaymentMethod() : savePaymentMethod()" 
                      class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                    <div>
                        <label class="font-bold text-gray-700 block mb-1">Tipo de Pago</label>
                        <select v-model="paymentForm.type" class="w-full border border-gray-200 rounded-xl p-2.5 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20">
                            <option value="yape">Yape</option>
                            <option value="plin">Plin</option>
                            <option value="bcp">BCP</option>
                            <option value="bbva">BBVA</option>
                            <option value="interbank">Interbank</option>
                        </select>
                    </div>
                    <div>
                        <label class="font-bold text-gray-700 block mb-1">Título Identificador</label>
                        <input v-model="paymentForm.title" type="text" class="w-full border border-gray-200 rounded-xl p-2.5 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" placeholder="Ej: Yape Oficial Donguando" required />
                    </div>
                    <div>
                        <label class="font-bold text-gray-700 block mb-1">Número Celular / Cuenta</label>
                        <input v-model="paymentForm.account_number" type="text" class="w-full border border-gray-200 rounded-xl p-2.5 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" placeholder="987654321" />
                    </div>
                    <div>
                        <label class="font-bold text-gray-700 block mb-1">Imagen QR (opcional)</label>
                        <input 
                            type="file" 
                            accept="image/*" 
                            @input="paymentForm.qr_image = $event.target.files[0]" 
                            class="w-full border border-gray-200 rounded-xl p-1.5 bg-gray-50/50 text-xs" 
                        />
                    </div> 
                    <div class="sm:col-span-2 lg:col-span-4 flex justify-end mt-2">
                        <button type="submit" class="bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold px-5 py-2.5 rounded-xl text-xs transition-all shadow-2xs">
                            {{ editingPaymentId ? 'Actualizar Método' : '➕ Agregar Método de Pago' }}
                        </button>
                    </div>              
                </form>

                <!-- Listado Registrado -->
                <div class="bg-white rounded-2xl border border-gray-100 p-5 shadow-2xs">
                    <h4 class="font-bold text-xs text-gray-900 uppercase tracking-wider mb-4">Métodos Registrados para la IA</h4>
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 text-xs">
                        <div v-for="method in paymentMethods" :key="method.id" class="border border-gray-200 p-4 rounded-2xl bg-gray-50/50 flex flex-col justify-between space-y-3">
                            <div>
                                <span class="font-extrabold uppercase px-2 py-0.5 rounded-md bg-emerald-100 text-emerald-800 text-[10px] tracking-wider">{{ method.type }}</span>
                                <p class="font-bold text-gray-900 text-sm mt-2">{{ method.title }}</p>
                                <p class="text-gray-500 font-mono text-xs mt-0.5">{{ method.account_number || 'Sin número registrado' }}</p>
                                <div v-if="method.qr_image" class="mt-2">
                                    <img :src="'/storage/' + method.qr_image" class="h-20 object-contain rounded-xl border border-gray-200 bg-white p-1" />
                                </div>
                            </div>
                            
                            <!-- Acciones -->
                            <div class="flex items-center justify-between pt-3 border-t border-gray-200/80">
                                <button @click="openEditPayment(method)" class="text-xs bg-blue-50 text-blue-600 hover:bg-blue-100 font-bold px-2.5 py-1 rounded-lg transition">✏️ Editar</button>
                                
                                <div class="flex items-center gap-2">
                                    <span class="text-[11px] font-semibold text-gray-500">{{ method.is_active ? 'Activo' : 'Inactivo' }}</span>
                                    <button 
                                        type="button"
                                        @click="togglePaymentActive(method)"
                                        :class="[
                                            'relative inline-flex h-5 w-9 items-center rounded-full transition-colors p-0.5',
                                            method.is_active ? 'bg-emerald-600' : 'bg-gray-300'
                                        ]"
                                    >
                                        <span :class="[
                                            'inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition',
                                            method.is_active ? 'translate-x-4' : 'translate-x-0'
                                        ]"></span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 4: Zonas de Delivery -->
            <div v-if="activeTab === 'delivery'" class="space-y-6">
                <!-- Formulario Agregar Zona -->
                <form @submit.prevent="saveDeliveryZone" class="bg-white p-5 rounded-2xl border border-gray-100 shadow-2xs grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                    <div>
                        <label class="font-bold text-gray-700 block mb-1">Nombre de Zona</label>
                        <input v-model="zoneForm.zone_name" type="text" class="w-full border border-gray-200 rounded-xl p-2.5 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" placeholder="Ej: Cono Este" required />
                    </div>
                    <div>
                        <label class="font-bold text-gray-700 block mb-1">Distritos (separados por coma)</label>
                        <input v-model="zoneForm.districts_raw" type="text" class="w-full border border-gray-200 rounded-xl p-2.5 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" placeholder="SJL, Ate, Santa Anita" required />
                    </div>
                    <div>
                        <label class="font-bold text-gray-700 block mb-1">Costo Envío (S/)</label>
                        <input v-model.number="zoneForm.cost" type="number" step="0.50" class="w-full border border-gray-200 rounded-xl p-2.5 bg-gray-50/50 focus:ring-2 focus:ring-blue-500/20" placeholder="10.00" required />
                    </div>
                    <div class="sm:col-span-2 lg:col-span-4 flex justify-end mt-2">
                        <button type="submit" class="bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold px-5 py-2.5 rounded-xl text-xs transition-all shadow-2xs">
                            ➕ Agregar Zona de Delivery
                        </button>
                    </div>
                </form>

                <!-- Tabla Tarifario -->
                <div class="bg-white rounded-2xl border border-gray-100 p-5 shadow-2xs">
                    <h4 class="font-bold text-xs text-gray-900 uppercase tracking-wider mb-4">Tarifario de Delivery Activo</h4>
                    
                    <div class="overflow-x-auto rounded-xl border border-gray-100">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-gray-50/80 text-gray-500 uppercase font-bold tracking-wider border-b border-gray-100">
                                <tr>
                                    <th class="p-3">Zona</th>
                                    <th class="p-3">Distritos Incluidos</th>
                                    <th class="p-3">Costo (S/)</th>
                                    <th class="p-3">Tiempo Estimado</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="zone in deliveryZones" :key="zone.id" class="hover:bg-blue-50/20 transition-colors">
                                    <td class="p-3 font-bold text-gray-900">{{ zone.zone_name }}</td>
                                    <td class="p-3 text-gray-600">{{ zone.districts ? zone.districts.join(', ') : '' }}</td>
                                    <td class="p-3 font-bold text-emerald-600">S/ {{ zone.cost }}</td>
                                    <td class="p-3 text-gray-500 font-medium">{{ zone.estimated_time || '24 a 48 hrs' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </AuthenticatedLayout>
</template>