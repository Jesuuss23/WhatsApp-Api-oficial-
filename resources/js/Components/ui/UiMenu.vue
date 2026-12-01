<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';

defineProps({
    align: { type: String, default: 'right' },
    width: { type: String, default: 'w-56' },
    placement: { type: String, default: 'bottom' }, // bottom | top
});
const open = ref(false);
const root = ref(null);
function onDoc(e) {
    if (open.value && root.value && !root.value.contains(e.target)) open.value = false;
}
function onKey(e) {
    if (e.key === 'Escape') open.value = false;
}
onMounted(() => {
    document.addEventListener('mousedown', onDoc);
    document.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => {
    document.removeEventListener('mousedown', onDoc);
    document.removeEventListener('keydown', onKey);
});
defineExpose({ close: () => (open.value = false) });
</script>

<template>
    <div ref="root" class="relative inline-block">
        <div @click="open = !open"><slot name="trigger" :open="open" /></div>
        <Transition enter-active-class="duration-100 ease-out" enter-from-class="opacity-0 scale-95" leave-active-class="duration-75" leave-to-class="opacity-0 scale-95">
            <div
                v-if="open"
                :class="[
                    'absolute z-50 overflow-hidden rounded-xl border border-line bg-surface p-1 shadow-pop',
                    width,
                    align === 'right' ? 'right-0' : 'left-0',
                    placement === 'top' ? 'bottom-full mb-2 origin-bottom' : 'mt-2 origin-top',
                ]"
                @click="open = false"
            >
                <slot />
            </div>
        </Transition>
    </div>
</template>
