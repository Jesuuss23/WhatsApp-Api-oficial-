<script setup>
import { ref, onMounted } from 'vue';

const props = defineProps({
    url: String,
    isAgent: Boolean,
});

const preview = ref(null);
const loading = ref(true);
const error = ref(false);

async function fetchPreview() {
    try {
        const response = await fetch(`/api/link-preview?url=${encodeURIComponent(props.url)}`);
        if (response.ok) {
            preview.value = await response.json();
        } else {
            error.value = true;
        }
    } catch (e) {
        error.value = true;
    } finally {
        loading.value = false;
    }
}

onMounted(() => {
    fetchPreview();
});
</script>

<template>
    <a :href="url" target="_blank" rel="noopener noreferrer" class="block no-underline">
        <div v-if="loading" class="text-xs opacity-50">Cargando vista previa...</div>
        <div v-else-if="error" class="text-xs underline" :class="isAgent ? 'text-white' : 'text-blue-600'">
            {{ url }}
        </div>
        <div v-else-if="preview && preview.title"
             class="border rounded overflow-hidden mt-1"
             :class="isAgent ? 'border-blue-400 bg-blue-400/20' : 'border-gray-200 bg-gray-50'">
            <img v-if="preview.image" :src="preview.image" alt="" class="w-full h-32 object-cover" />
            <div class="p-2">
                <p class="text-xs font-semibold truncate">{{ preview.title }}</p>
                <p class="text-xs opacity-70 truncate">{{ preview.description }}</p>
                <p class="text-xs opacity-50 truncate mt-1">{{ preview.domain }}</p>
            </div>
        </div>
    </a>
</template>