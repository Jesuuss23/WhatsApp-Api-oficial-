<script setup>
defineProps({
    referral: Object,
});
</script>

<template>
    <div class="bg-gradient-to-r from-blue-50 to-indigo-50 border border-blue-200 rounded-lg p-3 mb-2 text-sm">
        <div class="flex items-center gap-2 mb-1">
            <span class="text-blue-600 font-semibold text-xs">📢 Anuncio</span>
            <span class="text-gray-500 text-xs">{{ referral.headline || 'Hizo clic en un anuncio' }}</span>
        </div>
        
        <p v-if="referral.body" class="text-gray-700 text-xs leading-relaxed">
            {{ referral.body }}
        </p>
        
        <div v-if="referral.media_type === 'image' && referral.image_url" class="mt-2">
            <img :src="referral.image_url" alt="Anuncio" class="rounded max-h-32 object-cover" />
        </div>
        
        <div v-if="referral.source_url" class="mt-2">
            <a :href="referral.source_url" target="_blank" class="text-blue-600 text-xs underline">
                Ver anuncio original ↗
            </a>
        </div>
    </div>
</template>