<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useCatalogo } from '../stores/catalogo';
import { useCarrito } from '../stores/carrito';
import { CupoNoConfirmado, conConfirmacionDeCupo } from '../stores/confirmacionCupo';
import { dinero } from '../utils/formato';
import TarjetaProducto from '../components/TarjetaProducto.vue';
import LineaCarrito from '../components/LineaCarrito.vue';
import ModalCobro from '../components/ModalCobro.vue';
import TicketVenta from '../components/TicketVenta.vue';
import Icono from '../components/Icono.vue';

const catalogo = useCatalogo();
const carrito = useCarrito();

const grupoActivo = ref('todos');
const busqueda = ref('');
const cobrando = ref(false);
const errorCobro = ref('');
const ventaRecien = ref(null);
const avisoVenta = ref(null);
const carritoAbierto = ref(false);
let temporizadorAviso = null;

onMounted(() => catalogo.cargar());
onBeforeUnmount(() => clearTimeout(temporizadorAviso));

const productosVisibles = computed(() => {
    const grupo = catalogo.grupos.find((g) => g.clave === grupoActivo.value);
    let lista = catalogo.delGrupo(grupo?.tipos ?? null);

    const termino = busqueda.value.trim().toLowerCase();

    if (termino) {
        lista = lista.filter((p) =>
            p.nombre.toLowerCase().includes(termino) || String(p.codigo).toLowerCase().includes(termino)
        );
    }

    return lista;
});

const faltanDatos = computed(() => carrito.sinHorario.length > 0);

function agregar(producto) {
    carrito.agregar(producto);
    carritoAbierto.value = true;
}

function abrirCobro() {
    if (!carrito.puedeCobrar) return;
    errorCobro.value = '';
    cobrando.value = true;
}

async function cobrar({ pagos }) {
    errorCobro.value = '';

    try {
        // Si mientras se armaba la venta alguien compró en línea esos horarios, el
        // servidor responde 409 con quién está y aquí se le pregunta al cajero.
        const venta = await conConfirmacionDeCupo((aceptados) => carrito.cobrar(pagos, aceptados));
        cobrando.value = false;
        carritoAbierto.value = false;
        // El ticket se imprime solo; el aviso sustituye la confirmación que
        // antes daba el modal del ticket.
        ventaRecien.value = venta;
        avisoVenta.value = venta.folio;
        clearTimeout(temporizadorAviso);
        temporizadorAviso = setTimeout(() => { avisoVenta.value = null; }, 4000);
    } catch (e) {
        if (e instanceof CupoNoConfirmado) {
            // Se refrescan los horarios para que el cajero vea la ocupación real.
            carrito.lineas.forEach((l) => l.recorridos.forEach((_, i) => carrito.cargarHorarios(l.uid, i)));
            errorCobro.value = 'No se cobró. Cierra este cuadro y elige otro horario, o vuelve a cobrar para juntarlos.';
            return;
        }

        errorCobro.value = e.listaErrores?.[0] || e.message || 'No se pudo registrar la venta.';
    }
}
</script>

<template>
    <div class="flex h-full min-h-0">
        <!-- Catálogo -->
        <section class="flex min-w-0 flex-1 flex-col">
            <div class="shrink-0 space-y-3 border-b border-noche-700 p-3 sm:p-4">
                <div class="flex gap-2">
                    <input
                        v-model="busqueda"
                        type="search"
                        class="campo py-2.5"
                        placeholder="Buscar producto o código…"
                    >
                    <button
                        type="button"
                        class="btn-neutro relative shrink-0 px-4 lg:hidden"
                        @click="carritoAbierto = true"
                    >
                        <Icono nombre="carrito" />
                        <span
                            v-if="carrito.lineas.length"
                            class="absolute -right-1 -top-1 flex h-5 w-5 items-center justify-center rounded-full bg-acento-500 text-xs font-bold text-white"
                        >{{ carrito.lineas.length }}</span>
                    </button>
                </div>

                <div class="flex gap-1.5 overflow-x-auto pb-1">
                    <button
                        v-for="grupo in catalogo.grupos"
                        :key="grupo.clave"
                        type="button"
                        class="shrink-0 rounded-lg px-4 py-2 text-sm font-semibold transition"
                        :class="grupoActivo === grupo.clave
                            ? 'bg-slate-100 text-noche-900'
                            : 'bg-noche-700 text-slate-400 hover:text-slate-100'"
                        @click="grupoActivo = grupo.clave"
                    >
                        {{ grupo.etiqueta }}
                    </button>
                </div>
            </div>

            <div class="min-h-0 flex-1 overflow-y-auto p-3 sm:p-4">
                <p v-if="catalogo.cargando" class="py-12 text-center text-slate-500">Cargando catálogo…</p>

                <p v-else-if="!productosVisibles.length" class="py-12 text-center text-slate-500">
                    No hay productos que coincidan.
                </p>

                <div v-else class="grid grid-cols-1 gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                    <TarjetaProducto
                        v-for="producto in productosVisibles"
                        :key="producto.id"
                        :producto="producto"
                        @agregar="agregar"
                    />
                </div>
            </div>
        </section>

        <!-- Carrito -->
        <aside
            class="fixed inset-0 z-40 flex w-full flex-col border-l border-noche-700 bg-noche-800 lg:static lg:z-auto lg:w-[34rem] xl:w-[40rem] 2xl:w-[44rem]"
            :class="carritoAbierto ? 'flex' : 'hidden lg:flex'"
        >
            <div class="flex shrink-0 items-center justify-between border-b border-noche-700 px-4 py-3">
                <h2 class="text-base font-bold text-slate-100">
                    Venta actual
                    <span v-if="carrito.lineas.length" class="text-slate-500">· {{ carrito.lineas.length }}</span>
                </h2>
                <div class="flex items-center gap-1">
                    <!--
                        Cuando llega un grupo que paga por separado, se repite la venta
                        anterior y solo se ajusta lo que cambie, en vez de recapturar
                        todo persona por persona.
                    -->
                    <button
                        v-if="carrito.vacio && carrito.puedeDuplicar"
                        type="button"
                        class="btn-neutro min-h-0 px-3 py-1.5 text-sm"
                        title="Repite la venta anterior para ajustar solo lo necesario"
                        @click="carrito.duplicar()"
                    >
                        Duplicar anterior
                    </button>
                    <button
                        v-if="carrito.lineas.length"
                        type="button"
                        class="btn-fantasma min-h-0 px-3 py-1.5 text-sm"
                        @click="carrito.limpiar()"
                    >
                        Vaciar
                    </button>
                    <button type="button" class="btn-fantasma min-h-0 px-3 py-1.5 lg:hidden" @click="carritoAbierto = false">
                        Cerrar
                    </button>
                </div>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-3">
                <div v-if="carrito.vacio" class="flex h-full flex-col items-center justify-center gap-3 text-center text-slate-600">
                    <Icono nombre="carrito" clase="h-12 w-12" />
                    <p class="text-sm">Agrega productos para iniciar la venta</p>
                    <button
                        v-if="carrito.puedeDuplicar"
                        type="button"
                        class="btn-neutro min-h-0 px-4 py-2 text-sm"
                        @click="carrito.duplicar()"
                    >
                        Duplicar venta anterior
                    </button>
                </div>

                <LineaCarrito
                    v-for="linea in carrito.calculadas"
                    :key="linea.uid"
                    :linea="linea"
                />
            </div>

            <div v-if="!carrito.vacio" class="shrink-0 space-y-3 border-t border-noche-700 bg-noche-900/60 p-4">
                <div class="space-y-1 text-sm">
                    <div class="flex justify-between text-slate-400">
                        <span>Subtotal</span>
                        <span class="tabular">{{ dinero(carrito.subtotal) }}</span>
                    </div>
                    <div v-if="carrito.totalDescuento > 0" class="flex justify-between text-emerald-400">
                        <span>Descuento</span>
                        <span class="tabular">−{{ dinero(carrito.totalDescuento) }}</span>
                    </div>
                    <div class="flex justify-between border-t border-noche-700 pt-2 text-xl font-bold text-slate-100">
                        <span>Total</span>
                        <span class="tabular">{{ dinero(carrito.total) }}</span>
                    </div>
                </div>

                <p v-if="faltanDatos" class="flex items-start gap-2 rounded-lg bg-amber-600/15 px-3 py-2 text-xs text-amber-400">
                    <Icono nombre="alerta" clase="h-4 w-4 shrink-0" />
                    <span>
                        Falta elegir horario en
                        {{ carrito.sinHorario.length }}
                        {{ carrito.sinHorario.length === 1 ? 'recorrido' : 'recorridos' }}.
                    </span>
                </p>

                <button
                    type="button"
                    class="btn-primario w-full text-lg"
                    :disabled="!carrito.puedeCobrar"
                    @click="abrirCobro"
                >
                    Cobrar {{ dinero(carrito.total) }}
                </button>
            </div>
        </aside>

        <ModalCobro
            v-if="cobrando"
            :total="carrito.total"
            :guardando="carrito.guardando"
            :error="errorCobro"
            @cerrar="cobrando = false"
            @cobrar="cobrar"
        />

        <TicketVenta
            v-if="ventaRecien"
            :key="ventaRecien.folio"
            :venta="ventaRecien"
            solo-imprimir
            @cerrar="ventaRecien = null"
        />

        <div
            v-if="avisoVenta"
            class="no-imprimir fixed inset-x-0 top-4 z-50 mx-auto flex w-fit items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-lg"
            role="status"
        >
            <Icono nombre="check" clase="h-5 w-5" />
            Venta registrada · {{ avisoVenta }}
        </div>
    </div>
</template>
