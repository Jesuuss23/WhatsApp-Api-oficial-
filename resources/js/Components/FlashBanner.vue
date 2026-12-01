<script setup>
import { usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { CheckCircle2, X, XCircle } from 'lucide-vue-next';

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
        <div
            v-if="visible"
            role="status"
            class="fixed bottom-20 right-4 z-[90] flex max-w-sm items-start gap-3 rounded-xl border border-line bg-surface px-4 py-3 text-sm text-fg shadow-pop lg:bottom-4"
        >
            <component :is="visible.type === 'error' ? XCircle : CheckCircle2" :class="['mt-0.5 h-4 w-4 shrink-0', visible.type === 'error' ? 'text-danger' : 'text-success']" />
            <span class="flex-1">{{ visible.text }}</span>
            <button type="button" class="text-fg-subtle hover:text-fg" aria-label="Cerrar" @click="visible = null"><X class="h-4 w-4" /></button>
        </div>
    </Transition>
</template>
