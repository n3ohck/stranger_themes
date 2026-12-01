<script setup>
import { useConfirmacionCupo } from '../stores/confirmacionCupo';

/**
 * Diálogo único de "este horario ya no tiene lugar": muestra, por cada horario,
 * quién está ya y cuántos serían con el grupo nuevo. Se monta una vez en App.vue
 * y lo abre la tienda confirmacionCupo.
 */
const confirmacion = useConfirmacionCupo();

function hora(exceso) {
    return exceso.hora || String(exceso.inicio).slice(11, 16);
}

function titulo(exceso) {
    if (exceso.un_grupo && exceso.ocupados > 0) {
        return 'Es de un solo grupo y ya está ocupado';
    }

    return `Se pasaría del cupo: serían ${exceso.ocupados + exceso.personas} de ${exceso.capacidad}`;
}

const ORIGEN = {
    'en línea': 'compró en línea',
    'pagando en línea': 'está pagando en línea',
    mostrador: 'mostrador',
};
</script>

<template>
    <div
        v-if="confirmacion.abierto"
        class="fixed inset-0 z-[60] flex items-end justify-center bg-black/80 p-0 sm:items-center sm:p-4"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="sobrecupo-titulo"
    >
        <div class="tarjeta w-full max-w-lg overflow-hidden rounded-b-none border-2 border-sangre-500 sm:rounded-b-xl">
            <div class="border-b border-noche-600 bg-sangre-600/20 px-5 py-4">
                <h2 id="sobrecupo-titulo" class="text-lg font-bold text-sangre-400">Ese horario ya no tiene lugar</h2>
                <p class="mt-1 text-sm text-slate-300">
                    Revisa con el cliente antes de juntarlos. En la tienda en línea este horario ya no se vende.
                </p>
            </div>

            <div class="max-h-[60vh] space-y-4 overflow-y-auto p-5">
                <div
                    v-for="exceso in confirmacion.excesos"
                    :key="`${exceso.producto_id}-${exceso.inicio}`"
                    class="rounded-lg border border-noche-600 p-3"
                >
                    <p class="font-semibold text-slate-100">{{ exceso.producto }} · {{ hora(exceso) }}</p>
                    <p class="text-sm text-amber-400">{{ titulo(exceso) }}</p>

                    <ul class="mt-2 space-y-1 text-sm">
                        <li v-for="(grupo, i) in exceso.grupos" :key="i" class="flex justify-between gap-3 text-slate-300">
                            <span class="truncate">{{ grupo.nombre }} <span class="text-slate-500">({{ ORIGEN[grupo.origen] || grupo.origen }})</span></span>
                            <span class="tabular shrink-0">{{ grupo.personas }} {{ grupo.personas === 1 ? 'persona' : 'personas' }}</span>
                        </li>
                        <li class="flex justify-between gap-3 border-t border-noche-600 pt-1 font-semibold text-slate-100">
                            <span>Grupo nuevo</span>
                            <span class="tabular">+{{ exceso.personas }}</span>
                        </li>
                    </ul>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3 border-t border-noche-600 bg-noche-700/40 p-4">
                <button type="button" class="btn-neutro" autofocus @click="confirmacion.responder(false)">
                    Elegir otro horario
                </button>
                <button type="button" class="btn-primario bg-sangre-600 hover:bg-sangre-500" @click="confirmacion.responder(true)">
                    Juntarlos de todos modos
                </button>
            </div>
        </div>
    </div>
</template>
