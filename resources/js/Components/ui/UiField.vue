<script setup>
defineProps({
    label: { type: String, default: null },
    hint: { type: String, default: null },
    error: { type: String, default: null },
    for: { type: String, default: null },
    required: { type: Boolean, default: false },
});
</script>

<template>
    <div class="space-y-1.5">
        <div v-if="label || $slots.aside" class="flex items-center justify-between gap-2">
            <label v-if="label" :for="$props.for" class="ui-label">
                {{ label }}<span v-if="required" class="text-danger"> *</span>
            </label>
            <slot name="aside" />
        </div>
        <slot />
        <p v-if="error" class="text-xs font-medium text-danger">{{ error }}</p>
        <p v-else-if="hint" class="text-xs text-fg-subtle">{{ hint }}</p>
    </div>
</template>
