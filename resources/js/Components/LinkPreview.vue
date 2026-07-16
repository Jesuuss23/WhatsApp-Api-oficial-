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
        
        <!-- Estado de carga: esqueleto con animación -->
        <div v-if="loading"
             class="mt-2 rounded-xl border overflow-hidden animate-pulse"
             :class="isAgent ? 'border-blue-300 bg-blue-50/50' : 'border-gray-200 bg-gray-50'">
            <div class="h-24 bg-gray-200"></div>
            <div class="p-3 space-y-2">
                <div class="h-3 bg-gray-200 rounded w-3/4"></div>
                <div class="h-3 bg-gray-200 rounded w-1/2"></div>
            </div>
        </div>

        <!-- Error o sin datos suficientes: solo enlace -->
        <div v-else-if="error || !preview || !preview.title"
             class="mt-2 px-3 py-2 rounded-xl border text-xs underline break-all transition-colors duration-200"
             :class="isAgent ? 'border-blue-300 text-white hover:text-blue-100' : 'border-gray-200 text-blue-600 hover:text-blue-800 bg-white'">
            {{ url }}
        </div>

        <!-- Tarjeta de vista previa completa -->
        <div v-else
             class="mt-2 rounded-xl border overflow-hidden shadow-sm hover:shadow-md transition-shadow duration-300 bg-white max-w-[300px] group"
             :class="isAgent ? 'border-blue-300' : 'border-gray-200'">
             
            <!-- Imagen de vista previa con overlay -->
            <div v-if="preview.image" class="relative overflow-hidden h-28 bg-gray-100">
                <img :src="preview.image" alt=""
                     class="w-full h-full object-cover transition-transform duration-300 group-hover:scale-105" />
                <!-- Degradado sutil sobre la imagen -->
                <div class="absolute inset-0 bg-gradient-to-t from-black/20 to-transparent"></div>
            </div>
            <!-- Placeholder cuando no hay imagen -->
            <div v-else
                 class="h-16 flex items-center justify-center bg-gray-100 text-gray-400 text-sm">
                🌐 Sin imagen
            </div>

            <!-- Contenido de texto -->
            <div class="p-3">
                <!-- Título (máximo 2 líneas) -->
                <p class="text-sm font-semibold text-gray-900 leading-snug line-clamp-2">
                    {{ preview.title }}
                </p>
                <!-- Descripción (máximo 2 líneas) -->
                <p v-if="preview.description"
                   class="text-xs text-gray-600 mt-1 leading-relaxed line-clamp-2">
                    {{ preview.description }}
                </p>
                <!-- Dominio -->
                <div class="flex items-center mt-2 text-xs text-gray-400">
                    <svg class="w-3 h-3 mr-1 opacity-60" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"></path>
                    </svg>
                    <span class="truncate">{{ preview.domain }}</span>
                </div>
            </div>
        </div>
    </a>
</template>