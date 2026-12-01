<template>
    <div class="flex h-full flex-col items-center justify-center gap-6 border border-terror-borde bg-terror-panel/60 text-center">
        <p class="font-titular text-5xl text-white lg:text-6xl">{{ titulo }}</p>
        <button v-if="siguiente" type="button" class="btn-rojo" @click="$emit('elegir', siguiente)">
            Ver {{ etiqueta }}
        </button>
    </div>
</template>

<script setup>
import { computed } from 'vue';

import { fechaLarga } from '../../pos/utils/formato';

const props = defineProps({
    titulo: { type: String, required: true },
    siguiente: { type: String, default: null },
});

defineEmits(['elegir']);

const etiqueta = computed(() => fechaLarga(props.siguiente));
</script>
