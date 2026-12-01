<script setup>
import { ExternalLink, Megaphone } from 'lucide-vue-next';
defineProps({ referral: Object });
</script>

<template>
    <div class="rounded-xl border border-info/25 bg-info-soft p-3 text-sm">
        <p class="mb-1 flex items-center gap-1.5 text-xs font-semibold text-info">
            <Megaphone class="h-3.5 w-3.5" /> Llegó desde un anuncio
        </p>
        <p class="text-xs font-medium text-fg">{{ referral.headline || 'Hizo clic en un anuncio' }}</p>
        <p v-if="referral.body" class="mt-0.5 text-xs leading-relaxed text-fg-muted">{{ referral.body }}</p>
        <img v-if="referral.media_type === 'image' && referral.image_url" :src="referral.image_url" alt="Anuncio" class="mt-2 max-h-32 rounded-lg object-cover" loading="lazy" />
        <a v-if="referral.source_url" :href="referral.source_url" target="_blank" rel="noopener noreferrer" class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-info hover:underline">
            Ver anuncio <ExternalLink class="h-3 w-3" />
        </a>
    </div>
</template>
