<script setup>
/** Contenedor de tabla con scroll horizontal; usa <thead>/<tbody> normales dentro. */
defineProps({ minWidth: { type: String, default: '640px' } });
</script>

<template>
    <div class="overflow-x-auto">
        <table class="ui-table" :style="{ minWidth }">
            <slot />
        </table>
    </div>
</template>
