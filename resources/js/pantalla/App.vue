<template>
    <div class="flex h-full flex-col gap-3 px-5 pb-3 pt-4 lg:px-8" @pointerdown="tocar">
        <!-- Encabezado: marca, sucursal y reloj del servidor -->
        <header class="flex shrink-0 items-end justify-between gap-6">
            <div class="min-w-0">
                <p class="font-titular text-4xl leading-none text-terror-rojo lg:text-5xl">Stranger Themes</p>
                <h1 class="mt-1 truncate text-sm font-semibold uppercase tracking-[0.18em] text-white/80 lg:text-base">
                    {{ nombreSucursal }}
                </h1>
            </div>
            <div class="text-right">
                <p class="tabular text-4xl font-bold leading-none text-white lg:text-5xl">{{ reloj }}</p>
                <p class="mt-1 text-sm font-medium text-terror-texto lg:text-base">{{ fechaDeHoy }}</p>
            </div>
        </header>

        <!-- Días que abre la sucursal -->
        <TiraDias
            v-if="datos"
            class="shrink-0"
            :dias="diasDeLaTira"
            :hoy="datos.hoy"
            :seleccionada="datos.fecha"
            :cargando="cargando"
            @elegir="elegir"
        />

        <!-- Contenido -->
        <main class="relative min-h-0 flex-1">
            <div v-if="!datos" class="grid h-full place-items-center text-xl text-terror-texto">
                {{ error || 'Cargando horarios…' }}
            </div>

            <AvisoVacio v-else-if="!datos.abre" titulo="Este día no abrimos" :siguiente="siguienteDia" @elegir="elegir" />

            <AvisoVacio v-else-if="datos.recorridos.length === 0" titulo="No hay recorridos a la venta" />

            <AvisoVacio
                v-else-if="datos.horarios.length === 0"
                :titulo="esHoy ? 'Ya no hay salidas hoy' : 'No quedan salidas este día'"
                :siguiente="siguienteDia"
                @elegir="elegir"
            />

            <RejillaHorarios v-else :datos="datos" :es-hoy="esHoy" />
        </main>

        <!-- Pie: simbología y estado de la conexión -->
        <footer class="flex shrink-0 items-center justify-between gap-4 text-xs text-terror-texto lg:text-sm">
            <div class="flex items-center gap-5">
                <span class="flex items-center gap-2"><span class="punto bg-emerald-400"></span>Disponible</span>
                <span class="flex items-center gap-2"><span class="punto bg-amber-400"></span>Últimos lugares</span>
                <span class="flex items-center gap-2"><span class="punto bg-terror-rojo"></span>Lleno</span>
            </div>
            <p :class="desactualizado ? 'text-amber-300' : ''">
                <template v-if="desactualizado">Sin conexión · actualizado hace {{ minutosSinActualizar }} min</template>
                <template v-else>Compra tus boletos en taquilla</template>
            </p>
        </footer>
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

import { horarios } from './api';
import { aFecha, fechaLarga } from '../pos/utils/formato';
import AvisoVacio from './components/AvisoVacio.vue';
import RejillaHorarios from './components/RejillaHorarios.vue';
import TiraDias from './components/TiraDias.vue';

/** Cada cuánto se vuelve a pedir la disponibilidad. */
const REFRESCO_MS = 30 * 1000;
/** Tope de la espera creciente cuando no hay conexión. */
const REFRESCO_MAXIMO_MS = 5 * 60 * 1000;
/** Sin tocar la pantalla este tiempo, regresa a hoy. */
const INACTIVIDAD_MS = 2 * 60 * 1000;

const nombreSucursal = document.querySelector('meta[name="pantalla-sucursal"]')?.content || '';

const datos = ref(null);
const error = ref('');
const cargando = ref(false);
/** Día elegido por un cliente; null = hoy del servidor. */
const fechaElegida = ref(null);
/** Diferencia entre el reloj del servidor y el de la tableta. */
const desfaseMs = ref(0);
const ahoraLocal = ref(Date.now());
const ultimaRespuesta = ref(null);
const fallos = ref(0);

let temporizador = null;
let tictac = null;
let inactividad = null;
let candado = null;
let version = null;
let hoyCargado = null;

const ahoraServidor = computed(() => new Date(ahoraLocal.value + desfaseMs.value));

const reloj = computed(() => ahoraServidor.value
    .toLocaleTimeString('es-MX', { hour: 'numeric', minute: '2-digit', hour12: true })
    .replace(/\s?a\.\s?m\./i, ' am')
    .replace(/\s?p\.\s?m\./i, ' pm'));

const fechaDeHoy = computed(() => {
    const texto = datos.value ? fechaLarga(datos.value.hoy) : '';

    return texto.charAt(0).toUpperCase() + texto.slice(1);
});

/** Los días que abre; "Hoy" va siempre, aunque no abra, para poder regresar a él. */
const diasDeLaTira = computed(() => {
    if (!datos.value) return [];

    return datos.value.dias.includes(datos.value.hoy) ? datos.value.dias : [datos.value.hoy, ...datos.value.dias];
});

const esHoy = computed(() => datos.value && datos.value.fecha === datos.value.hoy);

const siguienteDia = computed(() => datos.value?.dias.find((dia) => dia > datos.value.fecha) || null);

const minutosSinActualizar = computed(() => ultimaRespuesta.value
    ? Math.max(1, Math.round((ahoraLocal.value - ultimaRespuesta.value) / 60000))
    : 0);

const desactualizado = computed(() => fallos.value > 0 && ahoraLocal.value - (ultimaRespuesta.value || 0) > 60 * 1000);

async function cargar() {
    clearTimeout(temporizador);
    cargando.value = true;

    try {
        const respuesta = await horarios(fechaElegida.value);

        // Hubo despliegue: la tableta no se recarga nunca por sí sola.
        if (version && respuesta.version && respuesta.version !== version) {
            window.location.reload();
            return;
        }
        version = respuesta.version || version;

        // Cambió el día en el servidor: se recarga, así la pantalla arranca
        // limpia cada día y vuelve a hoy.
        if (hoyCargado && respuesta.hoy !== hoyCargado) {
            window.location.reload();
            return;
        }
        hoyCargado = respuesta.hoy;

        desfaseMs.value = aFecha(respuesta.ahora).getTime() - Date.now();
        datos.value = respuesta;
        error.value = '';
        fallos.value = 0;
        ultimaRespuesta.value = Date.now();
    } catch (e) {
        // Día fuera de rango (por ejemplo, ya pasó): de regreso a hoy.
        if (e.estado === 422 && fechaElegida.value) {
            fechaElegida.value = null;
            cargando.value = false;
            return cargar();
        }

        // Se conserva lo último que se mostró: la pantalla nunca se queda en blanco.
        fallos.value += 1;
        error.value = e.message || 'Sin conexión.';
    } finally {
        cargando.value = false;
        programar();
    }
}

function programar() {
    clearTimeout(temporizador);

    if (document.hidden) {
        return; // En pausa mientras no se ve; se reanuda al volver.
    }

    const espera = Math.min(REFRESCO_MS * 2 ** fallos.value, REFRESCO_MAXIMO_MS);
    temporizador = setTimeout(cargar, espera);
}

function elegir(fecha) {
    fechaElegida.value = fecha && datos.value && fecha === datos.value.hoy ? null : fecha;
    cargar();
}

function tocar() {
    reiniciarInactividad();
    pedirCandado();
}

function reiniciarInactividad() {
    clearTimeout(inactividad);
    inactividad = setTimeout(() => {
        if (fechaElegida.value) {
            elegir(null);
        }
    }, INACTIVIDAD_MS);
}

/** Que la tableta no apague la pantalla. Solo funciona por https. */
async function pedirCandado() {
    if (candado || !('wakeLock' in navigator) || document.hidden) {
        return;
    }

    try {
        candado = await navigator.wakeLock.request('screen');
        candado.addEventListener('release', () => { candado = null; });
    } catch (e) {
        candado = null; // Sin permiso o sin soporte: se reintenta al siguiente toque.
    }
}

function alCambiarVisibilidad() {
    if (document.hidden) {
        clearTimeout(temporizador);
        return;
    }

    pedirCandado();
    cargar();
}

onMounted(() => {
    cargar();
    pedirCandado();
    reiniciarInactividad();
    tictac = setInterval(() => { ahoraLocal.value = Date.now(); }, 1000);
    document.addEventListener('visibilitychange', alCambiarVisibilidad);
});

onBeforeUnmount(() => {
    clearTimeout(temporizador);
    clearTimeout(inactividad);
    clearInterval(tictac);
    document.removeEventListener('visibilitychange', alCambiarVisibilidad);
});
</script>
