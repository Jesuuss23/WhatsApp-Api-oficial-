<script setup>
const model = defineModel({ type: [String, Number, Boolean, null], default: null });
defineProps({
    options: { type: Array, default: null }, // [{ value, label }] o strings
    placeholder: { type: String, default: null },
    error: { type: [String, Boolean], default: null },
    size: { type: String, default: 'md' },
});
</script>

<template>
    <select v-model="model" :class="['ui-input pr-8', size === 'sm' && 'py-1.5 text-xs', error && 'ui-input-error']">
        <option v-if="placeholder !== null" :value="null">{{ placeholder }}</option>
        <template v-if="options">
            <option v-for="o in options" :key="typeof o === 'object' ? o.value : o" :value="typeof o === 'object' ? o.value : o">
                {{ typeof o === 'object' ? o.label : o }}
            </option>
        </template>
        <slot />
    </select>
</template>
