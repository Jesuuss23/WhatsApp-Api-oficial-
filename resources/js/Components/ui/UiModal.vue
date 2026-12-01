<script setup>
import { onBeforeUnmount, watch } from 'vue';
import { X } from 'lucide-vue-next';

const props = defineProps({
    show: { type: Boolean, default: true },
    title: { type: String, default: null },
    description: { type: String, default: null },
    size: { type: String, default: 'md' }, // sm | md | lg | xl | full
    closeable: { type: Boolean, default: true },
    flush: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);

const widths = { sm: 'sm:max-w-sm', md: 'sm:max-w-lg', lg: 'sm:max-w-2xl', xl: 'sm:max-w-4xl', full: 'sm:max-w-6xl' };

function close() {
    if (props.closeable) emit('close');
}
function onKey(e) {
    if (e.key === 'Escape' && props.show) {
        e.stopPropagation();
        close();
    }
}
watch(
    () => props.show,
    (open) => {
        document.body.style.overflow = open ? 'hidden' : '';
        open ? window.addEventListener('keydown', onKey) : window.removeEventListener('keydown', onKey);
    },
    { immediate: true },
);
onBeforeUnmount(() => {
    document.body.style.overflow = '';
    window.removeEventListener('keydown', onKey);
});
</script>

<template>
    <Teleport to="body">
        <Transition enter-active-class="duration-150 ease-out" enter-from-class="opacity-0" leave-active-class="duration-100 ease-in" leave-to-class="opacity-0">
            <div v-if="show" class="fixed inset-0 z-[70] flex items-end justify-center sm:items-center sm:p-4" role="dialog" aria-modal="true">
                <div class="absolute inset-0 bg-overlay/50 backdrop-blur-[2px]" @click="close" />
                <div
                    :class="[
                        'relative flex max-h-[92vh] w-full flex-col overflow-hidden rounded-t-2xl border border-line bg-surface shadow-pop sm:rounded-2xl',
                        widths[size] ?? widths.md,
                    ]"
                >
                    <header v-if="title || $slots.header" class="flex items-start justify-between gap-4 border-b border-line px-5 py-4">
                        <slot name="header">
                            <div class="min-w-0">
                                <h2 class="text-base font-semibold text-fg">{{ title }}</h2>
                                <p v-if="description" class="mt-0.5 text-sm text-fg-subtle">{{ description }}</p>
                            </div>
                        </slot>
                        <button v-if="closeable" type="button" class="-mr-1 rounded-lg p-1 text-fg-subtle hover:bg-subtle hover:text-fg" aria-label="Cerrar" @click="close">
                            <X class="h-5 w-5" />
                        </button>
                    </header>
                    <div :class="['min-h-0 flex-1 overflow-y-auto', flush ? '' : 'px-5 py-4']">
                        <slot />
                    </div>
                    <footer v-if="$slots.footer" class="flex flex-wrap items-center justify-end gap-2 border-t border-line bg-subtle/40 px-5 py-3 safe-bottom">
                        <slot name="footer" />
                    </footer>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
