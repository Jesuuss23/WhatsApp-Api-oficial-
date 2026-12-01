<script setup>
import { ref } from 'vue';

const model = defineModel({ type: [String, null], default: '' });
defineProps({ error: { type: [String, Boolean], default: null }, rows: { type: [Number, String], default: 3 } });
const el = ref(null);
defineExpose({ focus: () => el.value?.focus(), el });
</script>

<template>
    <textarea ref="el" v-model="model" :rows="rows" :class="['ui-input resize-y leading-relaxed', error && 'ui-input-error']" />
</template>
