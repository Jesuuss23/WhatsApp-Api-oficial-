<script setup>
/** Etiqueta con el color que eligió el usuario (tags de contacto). */
defineProps({
    color: { type: String, default: '#94a3b8' },
    removable: { type: Boolean, default: false },
    size: { type: String, default: 'sm' },
});
defineEmits(['remove']);
</script>

<template>
    <span
        :class="['inline-flex max-w-full items-center gap-1.5 rounded-md border font-medium', size === 'xs' ? 'px-1.5 text-2xs' : 'px-2 py-0.5 text-xs']"
        :style="{ backgroundColor: color + '1f', borderColor: color + '55' }"
    >
        <span class="h-2 w-2 shrink-0 rounded-full" :style="{ backgroundColor: color }" />
        <span class="truncate text-fg"><slot /></span>
        <button v-if="removable" type="button" class="text-fg-subtle hover:text-fg" aria-label="Quitar" @click="$emit('remove')">×</button>
    </span>
</template>
