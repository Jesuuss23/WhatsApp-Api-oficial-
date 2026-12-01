<script setup>
const model = defineModel({ type: [Boolean, Array], default: false });
defineProps({ label: { type: String, default: null }, description: { type: String, default: null }, value: { default: null } });
</script>

<template>
    <label class="inline-flex cursor-pointer items-start gap-2.5 text-sm">
        <input v-model="model" type="checkbox" :value="value" class="ui-checkbox mt-0.5" />
        <span v-if="label || $slots.default" class="min-w-0">
            <span class="text-fg"><slot>{{ label }}</slot></span>
            <span v-if="description" class="block text-xs text-fg-subtle">{{ description }}</span>
        </span>
    </label>
</template>
