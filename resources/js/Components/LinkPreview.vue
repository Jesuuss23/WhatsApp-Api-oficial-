<script setup>
import { onMounted, ref } from 'vue';
import { Globe, Link2 } from 'lucide-vue-next';

const props = defineProps({ url: String, isAgent: Boolean });
const preview = ref(null);
const loading = ref(true);
const error = ref(false);

onMounted(async () => {
    try {
        const response = await fetch(`/api/link-preview?url=${encodeURIComponent(props.url)}`);
        response.ok ? (preview.value = await response.json()) : (error.value = true);
    } catch {
        error.value = true;
    } finally {
        loading.value = false;
    }
});
</script>

<template>
    <a :href="url" target="_blank" rel="noopener noreferrer" class="block max-w-[300px] no-underline">
        <div v-if="loading" class="mt-2 animate-pulse overflow-hidden rounded-lg border border-line bg-surface/60">
            <div class="h-20 bg-subtle" />
            <div class="space-y-2 p-3"><div class="h-3 w-3/4 rounded bg-subtle" /><div class="h-3 w-1/2 rounded bg-subtle" /></div>
        </div>
        <div v-else-if="error || !preview?.title" class="mt-1 hidden" />
        <div v-else class="mt-2 overflow-hidden rounded-lg border border-line bg-surface transition-shadow hover:shadow-card">
            <img v-if="preview.image" :src="preview.image" alt="" class="h-28 w-full object-cover" loading="lazy" />
            <div class="p-3">
                <p class="line-clamp-2 text-sm font-medium leading-snug text-fg">{{ preview.title }}</p>
                <p v-if="preview.description" class="mt-1 line-clamp-2 text-xs text-fg-muted">{{ preview.description }}</p>
                <p class="mt-2 flex items-center gap-1 text-2xs text-fg-subtle">
                    <component :is="preview.image ? Link2 : Globe" class="h-3 w-3" /><span class="truncate">{{ preview.domain }}</span>
                </p>
            </div>
        </div>
    </a>
</template>
