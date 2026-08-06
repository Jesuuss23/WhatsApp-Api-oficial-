<template>
    <img 
        :src="logoUrl" 
        alt="Logo Agropecuaria Don Guando" 
        v-bind="$attrs"
        class="h-9 w-auto object-contain"
        @error="onImageError"
    />
</template>

<script setup>
import { ref } from 'vue';

const logoUrl = ref('/storage/logo-don-guando-blanco.png');

const onImageError = () => {
    logoUrl.value = '/storage/uploads/2021/08/logo-don-guando-blanco.png';
};
</script>