<script setup>
import { computed, onMounted, ref } from 'vue';
import axios from 'axios';
import { Plus, Search } from 'lucide-vue-next';
import { useAbilities } from '@/composables/useAbilities';
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiInput from '@/Components/ui/UiInput.vue';

const props = defineProps({
    contactId: { type: Number, required: true },
    selected: { type: Array, default: () => [] },
});
const emit = defineEmits(['close', 'saved']);
const { can } = useAbilities();

const tags = ref([]);
const chosen = ref(props.selected.map((t) => t.id));
const query = ref('');
const saving = ref(false);
const newColor = ref('#0ea5e9');
const colors = ['#0ea5e9', '#22c55e', '#eab308', '#f97316', '#ef4444', '#a855f7', '#14b8a6', '#64748b'];

const filtered = computed(() => tags.value.filter((t) => t.nombre.toLowerCase().includes(query.value.toLowerCase())));
const canCreate = computed(() => can('tags.manage') && query.value.trim() && !tags.value.some((t) => t.nombre.toLowerCase() === query.value.trim().toLowerCase()));

onMounted(async () => {
    tags.value = (await axios.get('/api/tags')).data;
});

function toggle(id) {
    chosen.value = chosen.value.includes(id) ? chosen.value.filter((x) => x !== id) : [...chosen.value, id];
}

async function create() {
    const { data } = await axios.post(route('tags.store'), { nombre: query.value.trim(), color_hex: newColor.value });
    tags.value = [...tags.value, data.tag].sort((a, b) => a.nombre.localeCompare(b.nombre));
    chosen.value.push(data.tag.id);
    query.value = '';
}

async function save() {
    saving.value = true;
    try {
        const { data } = await axios.post(`/contacts/${props.contactId}/tags`, { tag_ids: chosen.value });
        emit('saved', data.tags);
        emit('close');
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <UiModal title="Etiquetas del cliente" size="sm" @close="emit('close')">
        <UiInput v-model="query" :icon="Search" :placeholder="can('tags.manage') ? 'Buscar o crear etiqueta' : 'Buscar etiqueta'" autofocus />
        <div v-if="canCreate" class="mt-3 flex items-center gap-2 rounded-lg border border-dashed border-line-strong p-2">
            <div class="flex gap-1">
                <button
                    v-for="c in colors"
                    :key="c"
                    type="button"
                    :class="['h-5 w-5 rounded-full ring-offset-2 ring-offset-surface', newColor === c && 'ring-2 ring-fg']"
                    :style="{ backgroundColor: c }"
                    :aria-label="'Color ' + c"
                    @click="newColor = c"
                />
            </div>
            <UiButton size="xs" variant="soft" :icon="Plus" class="ml-auto" @click="create">Crear “{{ query.trim() }}”</UiButton>
        </div>
        <ul class="mt-3 max-h-72 space-y-0.5 overflow-y-auto">
            <li v-for="t in filtered" :key="t.id">
                <label class="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-subtle">
                    <input type="checkbox" class="ui-checkbox" :checked="chosen.includes(t.id)" @change="toggle(t.id)" />
                    <span class="h-2.5 w-2.5 rounded-full" :style="{ backgroundColor: t.color_hex }" />
                    <span class="text-sm text-fg">{{ t.nombre }}</span>
                </label>
            </li>
            <li v-if="!filtered.length" class="py-6 text-center text-xs text-fg-subtle">Sin etiquetas</li>
        </ul>
        <template #footer>
            <UiButton @click="emit('close')">Cancelar</UiButton>
            <UiButton variant="primary" :loading="saving" @click="save">Guardar</UiButton>
        </template>
    </UiModal>
</template>
