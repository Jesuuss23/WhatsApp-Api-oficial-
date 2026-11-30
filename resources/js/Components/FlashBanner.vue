<script setup>
import { usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const page = usePage();
const visible = ref(null);
let timer = null;

watch(
    () => [page.props.flash?.success, page.props.flash?.error],
    ([success, error]) => {
        if (!success && !error) return;
        visible.value = error ? { type: 'error', text: error } : { type: 'success', text: success };
        clearTimeout(timer);
        timer = setTimeout(() => (visible.value = null), error ? 8000 : 4000);
    },
    { immediate: true },
);
</script>

<template>
    <Transition enter-from-class="opacity-0 translate-y-2" leave-to-class="opacity-0 translate-y-2" enter-active-class="transition" leave-active-class="transition">
        <div v-if="visible" role="status"
             :class="['fixed bottom-4 right-4 z-[60] max-w-sm rounded-xl px-4 py-3 text-sm shadow-lg flex items-start gap-3',
                      visible.type === 'error' ? 'bg-red-600 text-white' : 'bg-gray-900 text-white']">
            <span class="flex-1">{{ visible.text }}</span>
            <button type="button" class="opacity-70 hover:opacity-100" @click="visible = null" aria-label="Cerrar">✕</button>
        </div>
    </Transition>
</template>
