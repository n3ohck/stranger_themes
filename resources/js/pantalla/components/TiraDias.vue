<template>
    <nav class="tira flex gap-2 overflow-x-auto" aria-label="Días">
        <button
            v-for="dia in dias"
            :key="dia"
            type="button"
            class="dia"
            :class="dia === seleccionada ? 'dia-activo' : 'dia-inactivo'"
            :aria-pressed="dia === seleccionada"
            @click="$emit('elegir', dia)"
        >
            <span class="text-[0.7rem] font-semibold uppercase tracking-[0.14em] opacity-80">{{ arriba(dia) }}</span>
            <span class="text-base font-bold leading-tight lg:text-lg">{{ abajo(dia) }}</span>
        </button>
        <span v-if="cargando" class="ml-1 self-center text-xs text-terror-texto">Actualizando…</span>
    </nav>
</template>

<script setup>
import { aFecha, diaCorto, fechaCorta } from '../../pos/utils/formato';

const props = defineProps({
    dias: { type: Array, required: true },
    hoy: { type: String, required: true },
    seleccionada: { type: String, required: true },
    cargando: { type: Boolean, default: false },
});

defineEmits(['elegir']);

function esManana(dia) {
    const manana = aFecha(props.hoy);
    manana.setDate(manana.getDate() + 1);

    return aFecha(dia).getTime() === manana.getTime();
}

function arriba(dia) {
    if (dia === props.hoy) return 'Hoy';
    if (esManana(dia)) return 'Mañana';

    return diaCorto(dia);
}

function abajo(dia) {
    return fechaCorta(dia);
}
</script>
