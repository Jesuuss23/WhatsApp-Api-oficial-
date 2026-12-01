<script setup>
import { onMounted, ref } from 'vue';

defineOptions({ inheritAttrs: false });
const model = defineModel({ type: [String, Number, null], default: '' });
const props = defineProps({
    icon: { type: [Object, Function], default: null },
    error: { type: [String, Boolean], default: null },
    autofocus: { type: Boolean, default: false },
    size: { type: String, default: 'md' }, // sm | md
});

const input = ref(null);
onMounted(() => props.autofocus && input.value?.focus());
defineExpose({ focus: () => input.value?.focus(), el: input });
</script>

<template>
    <div :class="['relative', $attrs.class]">
        <component :is="icon" v-if="icon" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-fg-subtle" aria-hidden="true" />
        <input
            ref="input"
            v-model="model"
            v-bind="{ ...$attrs, class: undefined }"
            :class="['ui-input', icon && 'pl-9', size === 'sm' && 'py-1.5 text-xs', error && 'ui-input-error']"
            :aria-invalid="error ? 'true' : undefined"
        />
        <div v-if="$slots.trailing" class="absolute inset-y-0 right-2 flex items-center"><slot name="trailing" /></div>
    </div>
</template>
