<script setup>
import axios from 'axios';
import { computed, inject, ref } from 'vue';
import { Check, X } from 'lucide-vue-next';
import { uid } from './nodeMeta';

const props = defineProps({ node: Object, readonly: Boolean });
const emit = defineEmits(['remove', 'duplicate']);
const editor = inject('flowEditor');

const d = computed(() => props.node.data);
const t = computed(() => props.node.type);
const input = 'ui-input py-1.5 text-xs';
const label = 'mb-1 block text-xs font-medium text-fg';

const operators = {
    equals: 'es igual a', not_equals: 'no es igual a', contains: 'contiene', not_contains: 'no contiene',
    starts_with: 'empieza con', gt: 'mayor que', gte: 'mayor o igual', lt: 'menor que', lte: 'menor o igual',
    is_empty: 'está vacío', not_empty: 'no está vacío', has_tag: 'tiene la etiqueta', not_has_tag: 'no tiene la etiqueta',
};
const fieldOptions = computed(() => ({ ...editor.catalog.fields, etiqueta: 'Etiquetas del cliente', var: 'Variable propia' }));
const variables = computed(() => ['nombre', 'mensaje', 'respuesta', 'contacto.telefono', 'pedido.id', 'pedido.total', 'pedido.estado', 'var.nombre_variable']);
const weekdayNames = ['', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];

function toggleIn(list, value) {
    const i = list.indexOf(value);
    i === -1 ? list.push(value) : list.splice(i, 1);
}

// Palabras clave como texto separado por comas.
const keywordsText = computed({
    get: () => (d.value.keywords || []).join(', '),
    set: (v) => (d.value.keywords = v.split(',').map((k) => k.trim()).filter(Boolean)),
});
const paramsText = computed({
    get: () => (d.value.params || []).join('\n'),
    set: (v) => (d.value.params = v.split('\n')),
});

function ensureArray(key) {
    if (!Array.isArray(d.value[key])) d.value[key] = [];
    return d.value[key];
}

// Disparador: estados en los que no arranca.
function setTrigger(event) {
    d.value.event = event;
    const messageEvents = ['message_received', 'keyword', 'conversation_started', 'ad_referral'];
    if (!Array.isArray(d.value.skip_states)) d.value.skip_states = messageEvents.includes(event) ? ['humano'] : [];
}

const uploading = ref(false);
const uploadError = ref(null);
async function upload(e) {
    const file = e.target.files?.[0];
    if (!file) return;
    uploading.value = true;
    uploadError.value = null;
    const body = new FormData();
    body.append('file', file);
    try {
        const { data } = await axios.post(route('flows.upload'), body);
        Object.assign(d.value, { path: data.path, filename: data.filename, media_type: data.media_type, url: '' });
    } catch (err) {
        uploadError.value = err.response?.data?.message || 'No se pudo subir el archivo.';
    } finally {
        uploading.value = false;
    }
}
</script>

<template>
    <fieldset :disabled="readonly" class="space-y-4 text-xs">
        <div>
            <label :class="label">Nombre del paso</label>
            <input v-model="d.label" :class="input" :placeholder="editor.catalog.types[t]?.label" />
        </div>

        <!-- DISPARADOR -->
        <template v-if="t === 'trigger'">
            <div>
                <label :class="label">¿Cuándo empieza?</label>
                <select :value="d.event" @change="setTrigger($event.target.value)" :class="input">
                    <option v-for="(name, key) in editor.catalog.triggers" :key="key" :value="key">{{ name }}</option>
                </select>
            </div>

            <template v-if="d.event === 'keyword'">
                <div>
                    <label :class="label">Palabras clave (separadas por coma)</label>
                    <input v-model.lazy="keywordsText" :class="input" placeholder="precio, catálogo, carta" />
                </div>
                <div>
                    <label :class="label">Coincidencia</label>
                    <select v-model="d.match" :class="input">
                        <option value="contains">El mensaje contiene la palabra</option>
                        <option value="starts">El mensaje empieza con la palabra</option>
                        <option value="exact">El mensaje es exactamente la palabra</option>
                    </select>
                    <p class="mt-1 text-fg-subtle">No distingue mayúsculas ni tildes.</p>
                </div>
            </template>

            <div v-if="d.event === 'ad_referral'">
                <label :class="label">Solo si el anuncio contiene (opcional)</label>
                <input v-model="d.contains" :class="input" placeholder="Texto del anuncio o ID" />
            </div>

            <template v-if="d.event === 'tag_added' || d.event === 'scheduled'">
                <div>
                    <label :class="label">{{ d.event === 'scheduled' ? 'Enviar a contactos con estas etiquetas' : 'Etiquetas' }}</label>
                    <div class="flex flex-wrap gap-1.5">
                        <button v-for="tag in editor.tags" :key="tag.id" type="button" @click="toggleIn(ensureArray('tag_ids'), tag.id)"
                                :class="['px-2 py-1 rounded-lg border font-medium', (d.tag_ids || []).includes(tag.id) ? 'bg-primary border-primary text-primary-fg' : 'border-line text-fg-muted']">
                            {{ tag.nombre }}
                        </button>
                        <p v-if="!editor.tags.length" class="text-fg-subtle">Aún no hay etiquetas.</p>
                    </div>
                </div>
                <label v-if="d.event === 'tag_added'" class="flex items-center gap-2">
                    <input type="checkbox" v-model="d.include_existing" class="ui-checkbox" />
                    Aplicar también a quienes ya tienen la etiqueta
                </label>
            </template>

            <template v-if="d.event === 'inactivity'">
                <div>
                    <label :class="label">Horas sin actividad</label>
                    <input v-model.number="d.hours" type="number" min="1" max="720" :class="input" />
                </div>
                <div>
                    <label :class="label">Cuenta como inactivo</label>
                    <select v-model="d.who" :class="input">
                        <option value="customer">Le escribimos y el cliente no respondió</option>
                        <option value="any">Nadie escribió (ni el cliente ni nosotros)</option>
                    </select>
                </div>
            </template>

            <div v-if="d.event === 'order_status'">
                <label :class="label">Cuando el pedido pase a</label>
                <label v-for="(name, key) in editor.catalog.orderStatuses" :key="key" class="flex items-center gap-2 py-0.5">
                    <input type="checkbox" :checked="(d.statuses || []).includes(key)" @change="toggleIn(ensureArray('statuses'), key)" class="ui-checkbox" /> {{ name }}
                </label>
            </div>

            <template v-if="d.event === 'scheduled'">
                <div>
                    <label :class="label">Frecuencia</label>
                    <select v-model="d.mode" :class="input">
                        <option value="once">Una sola vez</option>
                        <option value="daily">Todos los días</option>
                        <option value="weekly">Algunos días de la semana</option>
                    </select>
                </div>
                <div v-if="(d.mode || 'once') === 'once'">
                    <label :class="label">Fecha y hora (hora de Lima)</label>
                    <input v-model="d.at" type="datetime-local" :class="input" />
                </div>
                <div v-else>
                    <label :class="label">Hora (hora de Lima)</label>
                    <input v-model="d.time" type="time" :class="input" />
                </div>
                <div v-if="d.mode === 'weekly'" class="flex flex-wrap gap-1">
                    <button v-for="day in [1,2,3,4,5,6,7]" :key="day" type="button" @click="toggleIn(ensureArray('days'), day)"
                            :class="['px-2 py-1 rounded-lg border font-medium', (d.days || []).includes(day) ? 'bg-primary border-primary text-primary-fg' : 'border-line text-fg-muted']">{{ weekdayNames[day].slice(0, 3) }}</button>
                </div>
                <div>
                    <label :class="label">Máximo de contactos por envío</label>
                    <input v-model.number="d.max_contacts" type="number" min="1" :max="editor.catalog.limits.max_scheduled_audience" :class="input" placeholder="100" />
                    <p class="mt-1 text-warning">Fuera de las 24 h de conversación, WhatsApp solo permite plantillas: usa «Enviar plantilla».</p>
                </div>
            </template>

            <div>
                <label :class="label">No iniciar si la conversación está</label>
                <label v-for="(name, key) in editor.catalog.conversationStatuses" :key="key" class="flex items-center gap-2 py-0.5">
                    <input type="checkbox" :checked="(d.skip_states || []).includes(key)" @change="toggleIn(ensureArray('skip_states'), key)" class="ui-checkbox" /> {{ name }}
                </label>
            </div>
        </template>

        <!-- ENVÍOS -->
        <template v-if="['send_text', 'send_buttons', 'send_list'].includes(t)">
            <div>
                <label :class="label">Mensaje</label>
                <textarea v-model="d.text" rows="5" :class="input" placeholder="Hola {{nombre}}, …"></textarea>
                <p class="mt-1 text-fg-subtle">Variables: <code v-for="v in variables" :key="v" class="mr-1 rounded bg-subtle px-1 font-mono" v-text="'{{' + v + '}}'"></code></p>
            </div>
        </template>

        <template v-if="t === 'send_text'">
            <div class="space-y-2 rounded-lg bg-warning-soft p-3">
                <p class="text-fg-muted">Si pasaron más de 24 h desde el último mensaje del cliente, WhatsApp solo acepta plantillas.</p>
                <label :class="label">Plantilla de respaldo (opcional)</label>
                <input v-model="d.fallback_template" :class="input" list="flow-templates" placeholder="nombre_de_plantilla" />
            </div>
        </template>

        <template v-if="t === 'send_template'">
            <div>
                <label :class="label">Plantilla aprobada</label>
                <input v-model="d.name" :class="input" list="flow-templates" placeholder="nombre_de_plantilla" />
            </div>
            <div>
                <label :class="label">Idioma</label>
                <input v-model="d.language" :class="input" placeholder="es" />
            </div>
            <div>
                <label :class="label">Valores de las variables {{ '{' }}{1}}, {{ '{' }}{2}}… (uno por línea)</label>
                <textarea v-model.lazy="paramsText" rows="3" :class="input" placeholder="{{nombre}}"></textarea>
            </div>
            <div>
                <label :class="label">Texto para el historial del chat (opcional)</label>
                <input v-model="d.preview" :class="input" />
            </div>
        </template>

        <template v-if="t === 'send_media'">
            <div>
                <label :class="label">Archivo</label>
                <input type="file" @change="upload" class="text-xs" />
                <p v-if="uploading" class="mt-1 text-fg-subtle">Subiendo…</p>
                <p v-if="uploadError" class="mt-1 text-danger">{{ uploadError }}</p>
                <p v-if="d.path" class="mt-1 flex items-center gap-1 text-success"><Check class="h-3 w-3" /> {{ d.filename || d.path }}</p>
            </div>
            <div>
                <label :class="label">Tipo</label>
                <select v-model="d.media_type" :class="input">
                    <option value="image">Imagen</option>
                    <option value="document">Documento (PDF, etc.)</option>
                    <option value="video">Video</option>
                </select>
            </div>
            <div>
                <label :class="label">Texto (opcional)</label>
                <input v-model="d.caption" :class="input" />
            </div>
        </template>

        <template v-if="t === 'send_buttons'">
            <div class="space-y-2">
                <label :class="label">Botones (máximo 3, hasta 20 letras)</label>
                <div v-for="(b, i) in d.buttons" :key="b.id" class="flex gap-1">
                    <input v-model="b.title" maxlength="20" :class="input" />
                    <button type="button" @click="d.buttons.splice(i, 1)" class="px-2 text-danger" aria-label="Quitar"><X class="h-3.5 w-3.5" /></button>
                </div>
                <button v-if="d.buttons.length < 3" type="button" @click="d.buttons.push({ id: uid('b'), title: '' })" class="font-medium text-primary hover:underline">+ Agregar botón</button>
            </div>
        </template>

        <template v-if="t === 'send_list'">
            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label :class="label">Texto del botón</label>
                    <input v-model="d.button" maxlength="20" :class="input" />
                </div>
                <div>
                    <label :class="label">Título de la sección</label>
                    <input v-model="d.section" maxlength="24" :class="input" />
                </div>
            </div>
            <div class="space-y-2">
                <label :class="label">Opciones (máximo 10)</label>
                <div v-for="(r, i) in d.rows" :key="r.id" class="space-y-1 rounded-lg border border-line p-2">
                    <div class="flex gap-1">
                        <input v-model="r.title" maxlength="24" :class="input" placeholder="Título" />
                        <button type="button" @click="d.rows.splice(i, 1)" class="px-2 text-danger" aria-label="Quitar"><X class="h-3.5 w-3.5" /></button>
                    </div>
                    <input v-model="r.description" maxlength="72" :class="input" placeholder="Descripción (opcional)" />
                </div>
                <button v-if="d.rows.length < 10" type="button" @click="d.rows.push({ id: uid('r'), title: '', description: '' })" class="font-medium text-primary hover:underline">+ Agregar opción</button>
            </div>
        </template>

        <div v-if="t === 'send_buttons' || t === 'send_list'">
            <label :class="label">Si no responde, seguir por «Sin respuesta» después de (horas)</label>
            <input v-model.number="d.timeout_hours" type="number" min="1" max="720" :class="input" />
        </div>

        <template v-if="t === 'ai_reply'">
            <div>
                <label :class="label">Modo</label>
                <select v-model="d.mode" :class="input">
                    <option value="generate">La IA redacta un mensaje con mi instrucción</option>
                    <option value="agent">La IA toma la conversación (vende, registra pedidos)</option>
                </select>
            </div>
            <div v-if="d.mode !== 'agent'">
                <label :class="label">Instrucción</label>
                <textarea v-model="d.instruction" rows="4" :class="input" placeholder="Pregúntale si pudo revisar el catálogo y ofrécele ayuda."></textarea>
            </div>
        </template>

        <template v-if="t === 'wait'">
            <div>
                <label :class="label">Esperar</label>
                <select v-model="d.mode" :class="input">
                    <option value="duration">Un tiempo fijo</option>
                    <option value="reply">Hasta que el cliente responda</option>
                </select>
            </div>
            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label :class="label">{{ d.mode === 'reply' ? 'Máximo' : 'Cantidad' }}</label>
                    <input v-model.number="d.amount" type="number" min="1" :class="input" />
                </div>
                <div>
                    <label :class="label">Unidad</label>
                    <select v-model="d.unit" :class="input">
                        <option value="minutes">Minutos</option>
                        <option value="hours">Horas</option>
                        <option value="days">Días</option>
                    </select>
                </div>
            </div>
        </template>

        <div v-if="t === 'add_tag' || t === 'remove_tag'">
            <label :class="label">Etiqueta</label>
            <select v-model="d.tag_id" :class="input">
                <option :value="null" disabled>Elige…</option>
                <option v-for="tag in editor.tags" :key="tag.id" :value="tag.id">{{ tag.nombre }}</option>
            </select>
        </div>

        <template v-if="t === 'assign_agent'">
            <div>
                <label :class="label">Asignar a</label>
                <select v-model="d.mode" :class="input">
                    <option value="round_robin">Repartir: quien tenga menos conversaciones</option>
                    <option value="user">Un asesor específico</option>
                </select>
            </div>
            <div v-if="d.mode === 'user'">
                <select v-model="d.user_id" :class="input">
                    <option :value="null" disabled>Elige…</option>
                    <option v-for="u in editor.users" :key="u.id" :value="u.id">{{ u.name }}</option>
                </select>
            </div>
            <div v-else>
                <label v-for="r in editor.roles" :key="r" class="flex items-center gap-2 py-0.5">
                    <input type="checkbox" :checked="(d.roles || []).includes(r)" @change="toggleIn(ensureArray('roles'), r)" class="ui-checkbox" /> {{ r }}
                </label>
            </div>
            <label class="flex items-center gap-2"><input type="checkbox" v-model="d.take_over" class="ui-checkbox" /> Pausar la IA (atiende el asesor)</label>
        </template>

        <template v-if="t === 'set_status'">
            <div>
                <label :class="label">Cambiar</label>
                <select v-model="d.target" @change="d.value = null" :class="input">
                    <option value="conversation">Estado de la conversación</option>
                    <option value="order">Estado del último pedido</option>
                </select>
            </div>
            <select v-model="d.value" :class="input">
                <option :value="null" disabled>Nuevo estado…</option>
                <option v-for="(name, key) in (d.target === 'order' ? editor.catalog.orderStatuses : editor.catalog.conversationStatuses)" :key="key" :value="key">{{ name }}</option>
            </select>
        </template>

        <template v-if="t === 'create_alert'">
            <div>
                <label :class="label">Título</label>
                <input v-model="d.title" :class="input" placeholder="Cliente mayorista pidió precios" />
            </div>
            <div>
                <label :class="label">Detalle</label>
                <textarea v-model="d.body" rows="3" :class="input" placeholder="{{nombre}} escribió: {{mensaje}}"></textarea>
            </div>
            <div>
                <label :class="label">Severidad</label>
                <select v-model="d.severity" :class="input">
                    <option v-for="s in editor.catalog.severities" :key="s" :value="s">{{ s }}</option>
                </select>
            </div>
        </template>

        <div v-if="t === 'payment_link'">
            <label :class="label">Mensaje (vacío = el configurado en IA)</label>
            <textarea v-model="d.text" rows="3" :class="input" placeholder="Paga aquí S/ {monto}: {link}"></textarea>
            <p class="mt-1 text-fg-subtle">Usa {monto}, {link}, {horas} y {pedido}. Sale por «Error» si no hay pedido pendiente o Culqi está apagado.</p>
        </div>

        <template v-if="t === 'http_request'">
            <div class="grid grid-cols-3 gap-2">
                <select v-model="d.method" :class="input">
                    <option v-for="m in ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']" :key="m">{{ m }}</option>
                </select>
                <input v-model="d.url" :class="input + ' col-span-2'" placeholder="https://mi-sistema.com/api" />
            </div>
            <div class="space-y-1">
                <label :class="label">Encabezados</label>
                <div v-for="(h, i) in ensureArray('headers')" :key="i" class="flex gap-1">
                    <input v-model="h.key" :class="input" placeholder="Authorization" />
                    <input v-model="h.value" :class="input" placeholder="Bearer …" />
                    <button type="button" @click="d.headers.splice(i, 1)" class="px-2 text-danger" aria-label="Quitar"><X class="h-3.5 w-3.5" /></button>
                </div>
                <button type="button" @click="ensureArray('headers').push({ key: '', value: '' })" class="font-medium text-primary hover:underline">+ Encabezado</button>
            </div>
            <div v-if="d.method !== 'GET'">
                <label :class="label">Cuerpo (JSON)</label>
                <textarea v-model="d.body" rows="4" :class="input + ' font-mono'" placeholder='{"telefono": "{{contacto.telefono}}"}'></textarea>
            </div>
            <div>
                <label :class="label">Guardar la respuesta en la variable</label>
                <input v-model="d.save_as" :class="input" placeholder="crm" />
                <p class="mt-1 text-fg-subtle">Luego úsala como <code v-text="'{{var.crm.campo}}'"></code>. No se permiten direcciones internas.</p>
            </div>
        </template>

        <template v-if="t === 'condition'">
            <div>
                <label :class="label">Debe cumplirse</label>
                <select v-model="d.match" :class="input">
                    <option value="all">Todas las reglas</option>
                    <option value="any">Al menos una regla</option>
                </select>
            </div>
            <div v-for="(rule, i) in d.rules" :key="i" class="space-y-1 rounded-lg border border-line p-2">
                <div class="flex gap-1">
                    <select v-model="rule.field" @change="rule.operator = rule.field === 'etiqueta' ? 'has_tag' : 'contains'" :class="input">
                        <option v-for="(name, key) in fieldOptions" :key="key" :value="key">{{ name }}</option>
                    </select>
                    <button type="button" @click="d.rules.splice(i, 1)" class="px-2 text-danger" aria-label="Quitar"><X class="h-3.5 w-3.5" /></button>
                </div>
                <input v-if="rule.field === 'var'" v-model="rule.var" :class="input" placeholder="nombre de la variable" />
                <select v-model="rule.operator" :class="input">
                    <template v-for="(name, key) in operators" :key="key">
                        <option v-if="(rule.field === 'etiqueta') === ['has_tag', 'not_has_tag'].includes(key)" :value="key">{{ name }}</option>
                    </template>
                </select>
                <select v-if="rule.field === 'etiqueta'" v-model="rule.value" :class="input">
                    <option v-for="tag in editor.tags" :key="tag.id" :value="tag.id">{{ tag.nombre }}</option>
                </select>
                <input v-else-if="!['is_empty', 'not_empty'].includes(rule.operator)" v-model="rule.value" :class="input" placeholder="valor (varios separados por coma en «contiene»)" />
            </div>
            <button type="button" @click="d.rules.push({ field: 'mensaje', operator: 'contains', value: '' })" class="font-medium text-primary hover:underline">+ Agregar regla</button>
        </template>

        <template v-if="t === 'switch'">
            <div>
                <label :class="label">Comparar</label>
                <select v-model="d.field" :class="input">
                    <option v-for="(name, key) in { ...editor.catalog.fields, var: 'Variable propia' }" :key="key" :value="key">{{ name }}</option>
                </select>
                <input v-if="d.field === 'var'" v-model="d.var" :class="input + ' mt-1'" placeholder="nombre de la variable" />
            </div>
            <div v-for="(c, i) in d.cases" :key="c.id" class="space-y-1 rounded-lg border border-line p-2">
                <div class="flex gap-1">
                    <input v-model="c.label" :class="input" placeholder="Nombre de la ruta" />
                    <button type="button" @click="d.cases.splice(i, 1)" class="px-2 text-danger" aria-label="Quitar"><X class="h-3.5 w-3.5" /></button>
                </div>
                <div class="flex gap-1">
                    <select v-model="c.operator" :class="input">
                        <option v-for="key in ['contains', 'equals', 'starts_with', 'gt', 'lt']" :key="key" :value="key">{{ operators[key] }}</option>
                    </select>
                    <input v-model="c.value" :class="input" placeholder="valor" />
                </div>
            </div>
            <button type="button" @click="d.cases.push({ id: uid('c'), operator: 'contains', value: '', label: '' })" class="font-medium text-primary hover:underline">+ Agregar ruta</button>
            <p class="text-fg-subtle">Se toma la primera ruta que coincide; si ninguna, sale por «Ninguna».</p>
        </template>

        <template v-if="t === 'set_variable'">
            <div>
                <label :class="label">Nombre</label>
                <input v-model="d.name" :class="input" placeholder="producto_elegido" />
            </div>
            <div>
                <label :class="label">Valor</label>
                <input v-model="d.value" :class="input" placeholder="{{respuesta}}" />
            </div>
        </template>

        <div v-if="t === 'business_hours'" class="space-y-1">
            <label :class="label">Horario (hora de Lima)</label>
            <div v-for="day in d.days" :key="day.day" class="flex items-center gap-2">
                <label class="flex items-center gap-1 w-24"><input type="checkbox" v-model="day.enabled" class="ui-checkbox" /> {{ weekdayNames[day.day] }}</label>
                <input v-model="day.from" type="time" :disabled="!day.enabled" :class="input" />
                <input v-model="day.to" type="time" :disabled="!day.enabled" :class="input" />
            </div>
        </div>

        <div v-if="!readonly && t !== 'trigger'" class="flex justify-between border-t border-line pt-3">
            <button type="button" @click="emit('duplicate')" class="font-medium text-fg-muted">Duplicar</button>
            <button type="button" @click="emit('remove')" class="font-medium text-danger">Eliminar paso</button>
        </div>
    </fieldset>
</template>
