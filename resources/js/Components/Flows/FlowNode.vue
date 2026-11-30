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
    <div :class="['w-60 rounded-2xl bg-white shadow-sm border-2 text-xs transition',
                  selected ? 'border-blue-500 shadow-md' : (hasError ? 'border-red-400' : meta.ring),
                  visited ? 'ring-4 ring-emerald-300' : '']">
        <Handle v-if="type !== 'trigger'" type="target" :position="Position.Left" class="!w-3 !h-3 !bg-slate-400 !border-2 !border-white" />

        <div class="flex items-center gap-2 px-3 py-2 border-b border-gray-100">
            <span :class="['h-7 w-7 rounded-lg flex items-center justify-center text-sm text-white shrink-0', meta.color]">{{ meta.icon }}</span>
            <div class="min-w-0">
                <p class="font-bold text-gray-900 truncate">{{ label }}</p>
                <p v-if="type === 'trigger'" class="text-[10px] uppercase tracking-wide text-violet-600 font-bold">Inicio</p>
            </div>
            <span v-if="hasError" class="ml-auto text-red-500 font-bold" title="Falta completar">!</span>
        </div>

        <p class="px-3 py-2 text-gray-600 break-words leading-snug">{{ text }}</p>

        <div v-if="multi" class="border-t border-gray-100 py-1">
            <div v-for="key in outs" :key="key" class="relative flex justify-end items-center pr-4 py-1">
                <span :class="['truncate max-w-[12rem] font-semibold', key === 'error' || key === 'no' || key === 'timeout' ? 'text-gray-500' : 'text-gray-700']">{{ outputLabel(node, key) }}</span>
                <Handle :id="key" type="source" :position="Position.Right" class="!w-3 !h-3 !bg-blue-500 !border-2 !border-white" style="top: 50%" />
            </div>
        </div>
        <Handle v-else id="next" type="source" :position="Position.Right" class="!w-3 !h-3 !bg-blue-500 !border-2 !border-white" />
    </div>
</template>
