<script setup>
import { Handle, Position } from '@vue-flow/core';
import { computed, inject } from 'vue';
import { META, outputLabel, outputs, summary } from './nodeMeta';

const props = defineProps({ id: String, type: String, data: Object, selected: Boolean });
const editor = inject('flowEditor');

const node = computed(() => ({ id: props.id, type: props.type, data: props.data }));
const meta = computed(() => META[props.type] || META.send_text);
const outs = computed(() => outputs(node.value));
const label = computed(() => props.data?.label || editor.catalog.types[props.type]?.label || props.type);
const text = computed(() => summary(node.value, editor));
const hasError = computed(() => editor.errorNodes.value.has(props.id));
const visited = computed(() => editor.highlight.value.has(props.id));
const multi = computed(() => outs.value.length > 1);
</script>

<template>
    <div
        :class="[
            'w-60 rounded-xl border-2 bg-surface text-xs shadow-sm transition',
            selected ? 'border-primary shadow-pop' : hasError ? 'border-danger/70' : meta.ring,
            visited ? 'ring-4 ring-success/40' : '',
        ]"
    >
        <Handle v-if="type !== 'trigger'" type="target" :position="Position.Left" class="!h-3 !w-3 !border-2 !border-surface !bg-fg-subtle" />

        <div class="flex items-center gap-2 border-b border-line px-3 py-2">
            <span :class="['flex h-7 w-7 shrink-0 items-center justify-center rounded-lg', meta.color]"><component :is="meta.icon" class="h-4 w-4" /></span>
            <div class="min-w-0">
                <p class="truncate font-semibold text-fg">{{ label }}</p>
                <p v-if="type === 'trigger'" class="text-[10px] font-semibold uppercase tracking-wide text-accent">Inicio</p>
            </div>
            <span v-if="hasError" class="ml-auto font-bold text-danger" title="Falta completar">!</span>
        </div>

        <p class="break-words px-3 py-2 leading-snug text-fg-muted">{{ text }}</p>

        <div v-if="multi" class="border-t border-line py-1">
            <div v-for="key in outs" :key="key" class="relative flex items-center justify-end py-1 pr-4">
                <span :class="['max-w-[12rem] truncate font-medium', ['error', 'no', 'timeout'].includes(key) ? 'text-fg-subtle' : 'text-fg']">{{ outputLabel(node, key) }}</span>
                <Handle :id="key" type="source" :position="Position.Right" class="!h-3 !w-3 !border-2 !border-surface !bg-primary" style="top: 50%" />
            </div>
        </div>
        <Handle v-else id="next" type="source" :position="Position.Right" class="!h-3 !w-3 !border-2 !border-surface !bg-primary" />
    </div>
</template>
