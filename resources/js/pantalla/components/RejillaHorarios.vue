<template>
    <div class="rejilla h-full" :style="estilo">
        <!-- Encabezado: un recorrido por columna -->
        <div class="celda-encabezado justify-start pl-4">Hora</div>
        <div v-for="recorrido in datos.recorridos" :key="recorrido.id" class="celda-encabezado">
            <span class="truncate">{{ recorrido.nombre }}</span>
        </div>

        <!-- Una fila por salida -->
        <template v-for="(horario, i) in datos.horarios" :key="horario.inicio">
            <div class="hora" :class="{ 'hora-proxima': esHoy && i === 0 }">
                <span class="tabular whitespace-nowrap font-bold leading-none text-white">{{ horario.etiqueta }}</span>
                <span v-if="esHoy && i === 0" class="proxima">Próxima</span>
            </div>
            <div
                v-for="celda in horario.recorridos"
                :key="celda.id"
                class="estado"
                :class="[COLOR[celda.estado], { 'fila-proxima': esHoy && i === 0 }]"
            >
                <template v-if="celda.estado === 'disponible'">
                    <span class="punto bg-emerald-400"></span>Disponible
                </template>
                <template v-else-if="celda.estado === 'ultimos'">
                    <span class="punto bg-amber-400"></span>
                    {{ celda.lugares === 1 ? 'Último lugar' : `Últimos ${celda.lugares} lugares` }}
                </template>
                <template v-else-if="celda.estado === 'lleno'">
                    <span class="punto bg-terror-rojo"></span>Lleno
                </template>
                <template v-else>
                    <span class="text-white/25">—</span>
                </template>
            </div>
        </template>
    </div>
</template>

<script setup>
import { computed } from 'vue';

/*
 * Clases escritas completas: Tailwind solo genera las que encuentra literales en
 * el código, así que un `estado-${...}` armado en tiempo de ejecución no existe.
 */
const COLOR = {
    disponible: 'estado-disponible',
    ultimos: 'estado-ultimos',
    lleno: 'estado-lleno',
    no_sale: 'estado-no-sale',
};

const props = defineProps({
    datos: { type: Object, required: true },
    esHoy: { type: Boolean, default: false },
});

/*
 * Las filas reparten el alto disponible: 13 salidas caben sin scroll en una
 * tableta de 768 px. Con pocas salidas (San Ángel) no crecen sin límite: el
 * alto máximo de la rejilla se fija por fila.
 */
const estilo = computed(() => {
    const filas = props.datos.horarios.length;

    return {
        '--filas': filas,
        gridTemplateColumns: `minmax(8.5rem, 0.8fr) repeat(${props.datos.recorridos.length}, minmax(0, 1fr))`,
        gridTemplateRows: `2.75rem repeat(${filas}, minmax(0, 1fr))`,
        maxHeight: `calc(2.75rem + ${filas} * 5.5rem)`,
    };
});
</script>
