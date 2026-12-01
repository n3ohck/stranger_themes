<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { api, apartadoGuardado, aIso, aFecha, fechaLarga, dinero, sinAcentos } from '../api';
import ApartadoActivo from '../components/ApartadoActivo.vue';
import Paso from '../components/Paso.vue';
import CampoCorreo from '../components/CampoCorreo.vue';
import CampoTelefono from '../components/CampoTelefono.vue';
import { correoValido, telefonoValido } from '../validacion';
import { etiquetaRango, precioPorPersona } from '../../shared/precio';

const cargando = ref(true);
const errorCarga = ref('');
const sucursales = ref([]);
const productos = ref([]);

const sucursalId = ref(null);
const productoId = ref(null);
const fecha = ref('');
const personas = ref(2);

const horarios = ref([]);
const horaElegida = ref('');
// En un paquete el cliente elige la hora de cada recorrido: `recorridosDia` trae
// los horarios de cada uno y `horas` lo elegido, en el orden del paquete.
const recorridosDia = ref([]);
const horas = ref([]);
const intervalo = ref(30);
const buscandoHorarios = ref(false);
const avisoHorarios = ref('');

const codigo = ref('');
const descuento = ref(null);      // importes que devolvió el servidor
const validandoCodigo = ref(false);
const errorCodigo = ref('');

const cliente = reactive({ nombre: '', email: '', telefono: '' });

// Anti-bots: un campo que una persona no ve (si llega lleno, fue un bot) y el
// tiempo que tardó en llenar la pantalla, medido aquí para no depender del reloj
// del servidor. Ver CheckoutController::rechazarBots().
const trampa = ref('');
const cargadaEn = Date.now();

const modoPrueba = ref(false);
const parametros = new URLSearchParams(window.location.search);
// Con referencia, el aviso de cancelación lo da la cuenta regresiva del apartado.
const avisoRegreso = parametros.has('pago_invalido')
    ? 'No pudimos confirmar ese pago. Si se hizo un cargo, escríbenos con tu correo y lo revisamos.'
    : parametros.has('cancelado') && !parametros.has('compra')
        ? 'Cancelaste el pago. El horario que elegiste sigue apartado hasta 30 minutos desde que pulsaste Pagar.'
        : '';

// Apartado de esta pestaña que todavía puede estar corriendo: el de la URL de
// cancelación de Stripe o el que se guardó antes de ir a pagar.
const apartadoRef = ref(parametros.get('compra') || apartadoGuardado.leer());
const enviando = ref(false);
const errorPago = ref('');

const sucursal = computed(() => sucursales.value.find((s) => s.id === sucursalId.value) || null);
const producto = computed(() => productos.value.find((p) => p.id === productoId.value) || null);

const productosDeSucursal = computed(() =>
    productos.value.filter((p) => p.sucursal_id === sucursalId.value)
);

const recorridos = computed(() => productosDeSucursal.value.filter((p) => p.tipo === 'tour'));
const paquetes = computed(() => productosDeSucursal.value.filter((p) => p.tipo === 'tour_paquete'));

// Con rangos por personas, el precio de cada persona depende del tamaño del grupo;
// con código se parte del precio base y el rango no cuenta.
const precioPersona = computed(() => (producto.value ? precioPorPersona(producto.value, personas.value, Boolean(descuento.value)) : 0));
const rangos = computed(() => producto.value?.rangos_precio || []);
const subtotal = computed(() => precioPersona.value * personas.value);
const ahorro = computed(() => (descuento.value ? descuento.value.descuento : 0));
const total = computed(() => (descuento.value ? descuento.value.total : subtotal.value));

const capacidad = computed(() => producto.value?.capacidad || 20);

/** Próximos 45 días en los que la sucursal abre. */
const diasDisponibles = computed(() => {
    if (!sucursal.value) return [];

    const abiertos = (sucursal.value.dias_abiertos || []).map(sinAcentos);
    const nombres = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
    const hoy = new Date();
    hoy.setHours(0, 0, 0, 0);
    const dias = [];

    for (let i = 0; i < 45 && dias.length < 24; i++) {
        const d = new Date(hoy);
        d.setDate(d.getDate() + i);
        if (abiertos.includes(nombres[d.getDay()])) dias.push(aIso(d));
    }

    return dias;
});

const esPaquete = computed(() => (producto.value?.recorridos?.length || 0) > 1);

/** Ya hay hora para todo: la del tour, o la de cada recorrido del paquete. */
const horarioCompleto = computed(() =>
    esPaquete.value
        ? recorridosDia.value.length > 0 && recorridosDia.value.every((_, i) => !!horas.value[i])
        : !!horaElegida.value
);

/** Recorridos del paquete con su hora elegida, en orden de hora, para el resumen. */
const itinerario = computed(() =>
    recorridosDia.value
        .map((r, i) => ({
            nombre: r.nombre,
            inicio: horas.value[i],
            etiqueta: r.horarios.find((h) => h.inicio === horas.value[i])?.etiqueta,
        }))
        .filter((r) => r.inicio)
        .sort((a, b) => minutos(a.inicio) - minutos(b.inicio))
);

function minutos(hora) {
    const [h, m] = String(hora).split(':').map(Number);
    return h * 60 + m;
}

/**
 * El grupo no puede estar en dos recorridos a la vez: una hora choca si otro
 * recorrido ya elegido sale a menos de un intervalo. Devuelve con cuál choca.
 * Es la misma regla del punto de venta, y el servidor la vuelve a revisar.
 */
function chocaCon(indice, inicio) {
    const otro = recorridosDia.value.findIndex((_, i) =>
        i !== indice && horas.value[i] && Math.abs(minutos(horas.value[i]) - minutos(inicio)) < intervalo.value
    );

    return otro === -1 ? null : recorridosDia.value[otro].nombre;
}

function elegirHora(indice, inicio) {
    if (chocaCon(indice, inicio)) return;

    const nuevas = [...horas.value];
    // Tocar la hora elegida la quita, para poder acomodar las demás.
    nuevas[indice] = nuevas[indice] === inicio ? '' : inicio;
    horas.value = nuevas;

    if (nuevas[indice]) sugerirSiguientes(indice);
}

/**
 * Encadena los recorridos que siguen y no tienen hora: el primer horario libre
 * que empiece al menos un intervalo después del anterior. Solo sugiere; el
 * cliente puede cambiarlo.
 */
function sugerirSiguientes(desde) {
    for (let i = desde + 1; i < recorridosDia.value.length; i++) {
        const anterior = horas.value[i - 1];
        if (horas.value[i] || !anterior) return;

        const minimo = minutos(anterior) + intervalo.value;
        const sugerido = recorridosDia.value[i].horarios.find(
            (h) => minutos(h.inicio) >= minimo && !chocaCon(i, h.inicio)
        );

        if (!sugerido) return;

        const nuevas = [...horas.value];
        nuevas[i] = sugerido.inicio;
        horas.value = nuevas;
    }
}

const puedePagar = computed(() =>
    producto.value && fecha.value && horarioCompleto.value && apartadoListo.value &&
    cliente.nombre.trim().length >= 3 && correoValido(cliente.email) && telefonoValido(cliente.telefono) &&
    personas.value >= 1 && personas.value <= capacidad.value
);

onMounted(async () => {
    try {
        const datos = await api.catalogo();
        sucursales.value = datos.sucursales;
        productos.value = datos.productos;
        modoPrueba.value = !!datos.modo_prueba;
        if (sucursales.value.length === 1) sucursalId.value = sucursales.value[0].id;
    } catch (e) {
        errorCarga.value = e.message;
    } finally {
        cargando.value = false;
    }
});

// Cambiar de sucursal o de recorrido invalida lo elegido después, para que nadie
// termine pagando un horario que ya no corresponde a lo que ve en pantalla.
watch(sucursalId, () => { productoId.value = null; fecha.value = ''; quitarHoras(); horarios.value = []; recorridosDia.value = []; quitarCodigo(); });
// El código depende del producto y del número de personas, así que al cambiar
// cualquiera de los dos se revalida contra el servidor en vez de arrastrar
// importes que ya no corresponden.
watch(productoId, () => { quitarHoras(); recorridosDia.value = []; revalidarCodigo(); if (fecha.value) cargarHorarios(); });
watch(personas, () => revalidarCodigo());
watch(fecha, () => { quitarHoras(); cargarHorarios(); });

function quitarHoras() {
    horaElegida.value = '';
    horas.value = [];
}
watch(personas, () => {
    if (producto.value?.capacidad && personas.value > producto.value.capacidad) {
        personas.value = producto.value.capacidad;
    }
});
// Los horarios dependen del tamaño del grupo: uno con 3 lugares sirve para una
// pareja pero no para cinco amigos.
watch(personas, () => { if (fecha.value) cargarHorarios(); });

let consulta = 0;

async function cargarHorarios() {
    const esta = ++consulta;
    horarios.value = [];
    avisoHorarios.value = '';

    if (!sucursalId.value || !productoId.value || !fecha.value) return;

    buscandoHorarios.value = true;

    try {
        const datos = await api.disponibilidad({
            sucursal_id: sucursalId.value,
            producto_id: productoId.value,
            fecha: fecha.value,
            personas: personas.value,
            // El horario que el cliente ya tiene apartado no cuenta como ocupado:
            // si no, desaparecería de su propia lista.
            ...(apartadoVigente.value && apartadoRef.value ? { excluir: apartadoRef.value } : {}),
        });

        // Con los botones de personas llegan varias respuestas; solo vale la última.
        if (esta !== consulta) return;

        horarios.value = datos.horarios;
        recorridosDia.value = datos.recorridos || [];
        intervalo.value = datos.intervalo || 30;

        // El horario elegido pudo quedarse sin lugar para el grupo nuevo.
        if (horaElegida.value && !datos.horarios.some((h) => h.inicio === horaElegida.value)) {
            horaElegida.value = '';
        }
        horas.value = recorridosDia.value.map((r, i) =>
            r.horarios.some((h) => h.inicio === horas.value[i]) ? horas.value[i] : ''
        );

        const grupo = `${personas.value} ${personas.value === 1 ? 'persona' : 'personas'}`;
        const sinLugar = esPaquete.value
            ? recorridosDia.value.find((r) => !r.horarios.length)
            : null;

        if (!datos.abierto) {
            avisoHorarios.value = 'Ese día no abrimos. Elige otra fecha.';
        } else if (sinLugar) {
            avisoHorarios.value = `No quedan lugares para ${grupo} en ${sinLugar.nombre} ese día. Prueba con otra fecha.`;
        } else if (!esPaquete.value && !datos.horarios.length) {
            avisoHorarios.value = `No quedan lugares para ${grupo} ese día. Prueba con otra fecha.`;
        }
    } catch (e) {
        avisoHorarios.value = e.primero;
    } finally {
        buscandoHorarios.value = false;
    }
}

async function aplicarCodigo() {
    const texto = codigo.value.trim();
    errorCodigo.value = '';

    if (!texto) { quitarCodigo(); return; }
    if (!productoId.value) { errorCodigo.value = 'Elige primero un recorrido.'; return; }

    validandoCodigo.value = true;

    try {
        const datos = await api.descuento({
            producto_id: productoId.value,
            personas: personas.value,
            codigo: texto,
        });

        if (!datos.valido) {
            descuento.value = null;
            errorCodigo.value = datos.mensaje;
            return;
        }

        descuento.value = datos;
    } catch (e) {
        descuento.value = null;
        errorCodigo.value = e.primero;
    } finally {
        validandoCodigo.value = false;
    }
}

function quitarCodigo() {
    codigo.value = '';
    descuento.value = null;
    errorCodigo.value = '';
}

/** Si ya había un código aplicado, se vuelve a validar con los datos nuevos. */
function revalidarCodigo() {
    if (descuento.value || errorCodigo.value) {
        if (codigo.value.trim()) aplicarCodigo(); else quitarCodigo();
    }
}

/**
 * Clave de idempotencia del intento de pago. Se conserva mientras la compra sea
 * la misma, para que un reintento tras perder la conexión recupere la sesión de
 * Stripe que el servidor ya creó en vez de apartar otra. Cambia si cambian los
 * datos o si el servidor contestó (aceptó o rechazó ese intento).
 */
let intento = null;

function nuevaClave() {
    if (window.crypto?.randomUUID) return window.crypto.randomUUID();

    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}

function claveDe(compra) {
    const firma = JSON.stringify(compra);

    if (!intento || intento.firma !== firma) {
        intento = { firma, clave: nuevaClave() };
    }

    return intento.clave;
}

/**
 * Apartado del horario elegido. En cuanto el cliente completa el horario (la
 * hora del tour, o la de cada recorrido del paquete) se aparta en el servidor y
 * empieza a correr el reloj: 5 minutos para llenar sus datos y pagar, también
 * mientras está en Stripe. Si cambia de horario, personas o fecha, el apartado
 * anterior se suelta y se aparta el nuevo.
 */
const apartadoVigente = ref(!!apartadoRef.value);
const apartando = ref(false);
const errorApartado = ref('');
let seleccionApartada = null;
// Último apartado de esta pestaña, aunque ya se haya soltado: se manda como
// `reemplaza` para que el nuevo herede su vencimiento y cambiar de horario
// (o desmarcarlo y elegir otro) no reinicie los 5 minutos.
let ultimaReferencia = apartadoRef.value;
let temporizadorApartar = null;

/** Lo que define el apartado; null mientras falte alguna hora. */
const seleccion = computed(() => {
    if (!producto.value || !fecha.value || !horarioCompleto.value) return null;

    return JSON.stringify({
        sucursal_id: sucursalId.value,
        producto_id: productoId.value,
        personas: personas.value,
        fecha: fecha.value,
        ...(esPaquete.value ? { horas: [...horas.value] } : { hora: horaElegida.value }),
    });
});

// Copia reactiva de seleccionApartada, para que la pantalla sepa si lo apartado
// corresponde a lo que se ve.
const seleccionApartadaVista = ref(null);

/** Hay apartado vigente y corresponde a lo que se ve en pantalla. */
const apartadoListo = computed(() =>
    apartadoVigente.value && !apartando.value && !!seleccion.value && seleccion.value === seleccionApartadaVista.value
);

watch(seleccion, (nueva) => {
    clearTimeout(temporizadorApartar);
    errorApartado.value = '';

    if (!nueva) {
        // Se quitó el horario (cambió de recorrido, de fecha o tocó la hora
        // elegida): el apartado ya no corresponde a nada.
        if (apartadoVigente.value && seleccionApartada) soltarApartado();
        return;
    }

    if (nueva === seleccionApartada && apartadoVigente.value) return;

    // Un respiro para los clics seguidos (botones de personas, horas sugeridas
    // del paquete) antes de apartar.
    temporizadorApartar = setTimeout(() => apartar(nueva), 350);
});

async function apartar(firma) {
    // El servidor rechaza como bot lo que llega a menos de 3 s de cargar la página.
    const espera = 3100 - (Date.now() - cargadaEn);
    if (espera > 0) await new Promise((r) => setTimeout(r, espera));
    if (seleccion.value !== firma) return;

    apartando.value = true;

    try {
        const datos = await api.apartar({
            ...JSON.parse(firma),
            reemplaza: apartadoRef.value || ultimaReferencia || null,
            sitio_web: trampa.value,
            tiempo_llenado: Date.now() - cargadaEn,
        });

        // Mientras llegaba la respuesta cambió la selección: este ya no sirve.
        if (seleccion.value !== firma) {
            api.liberar(datos.referencia).catch(() => {});
            return;
        }

        seleccionApartada = firma;
        seleccionApartadaVista.value = firma;
        apartadoVigente.value = true;
        apartadoRef.value = datos.referencia;
        ultimaReferencia = datos.referencia;
        apartadoGuardado.guardar(datos.referencia);
        intento = null;
        limpiarParametros();
    } catch (e) {
        errorApartado.value = e.primero;
        apartadoVigente.value = false;
        // Lo más común: alguien más apartó ese horario mientras lo elegía.
        quitarHoras();
        cargarHorarios();
    } finally {
        apartando.value = false;
    }
}

/** Suelta el apartado actual sin esperar respuesta y quita el reloj. */
function soltarApartado() {
    const referencia = apartadoRef.value;
    olvidarApartado();
    apartadoRef.value = null;

    if (referencia) api.liberar(referencia).catch(() => {});
}

function olvidarApartado() {
    apartadoVigente.value = false;
    seleccionApartada = null;
    seleccionApartadaVista.value = null;
    apartadoGuardado.olvidar();
    intento = null;
}

function limpiarParametros() {
    if (parametros.has('compra') || parametros.has('cancelado')) {
        window.history.replaceState({}, '', window.location.pathname);
    }
}

/**
 * Se acabó el tiempo: el horario vuelve a ofrecerse y hay que elegirlo de nuevo.
 * El aviso de "se acabó el tiempo" se queda a la vista hasta que lo cierren.
 */
function apartadoVencido() {
    olvidarApartado();
    limpiarParametros();
    quitarHoras();
    if (fecha.value) cargarHorarios();
}

/** Liberado con el botón, o ya no hay nada que mostrar (pagado, desconocido). */
function terminarApartado() {
    olvidarApartado();
    apartadoRef.value = null;
    limpiarParametros();
    quitarHoras();
    if (fecha.value) cargarHorarios();
}

/**
 * Regreso con Atrás desde Stripe: el navegador puede restaurar la página tal como
 * quedó (botón en "Llevándote al pago…"), sin volver a montarla.
 */
window.addEventListener('pageshow', (evento) => {
    if (!evento.persisted) return;

    enviando.value = false;
    apartadoRef.value = apartadoGuardado.leer();
});

async function pagar() {
    errorPago.value = '';
    enviando.value = true;

    const compra = {
        referencia: apartadoRef.value,
        nombre: cliente.nombre.trim(),
        email: cliente.email.trim(),
        telefono: cliente.telefono.trim() || null,
        codigo_descuento: descuento.value ? descuento.value.codigo : null,
    };

    try {
        const datos = await api.checkout({
            ...compra,
            clave_idempotencia: claveDe(compra),
            sitio_web: trampa.value,
            tiempo_llenado: Date.now() - cargadaEn,
        });

        window.location.href = datos.url;
    } catch (e) {
        // Con respuesta del servidor el intento quedó resuelto: el siguiente es
        // otro. Sin respuesta (se cayó la red) se reintenta con la misma clave.
        if (e.estado) intento = null;

        errorPago.value = e.primero || 'Se perdió la conexión. Revisa tu internet y vuelve a pulsar Pagar.';

        // Se le acabó el tiempo justo al pulsar Pagar.
        if (e.estado === 409) apartadoVencido();

        enviando.value = false;
    }
}
</script>

<template>
    <div class="mx-auto max-w-3xl px-4 py-10">
        <div class="mb-10 text-center">
            <h1 class="font-titular text-5xl leading-tight text-terror-rojo sm:text-6xl">Compra tus boletos</h1>
            <p class="mt-2 text-sm">Elige tu recorrido, tu horario y listo. Te enviamos los boletos por correo.</p>
        </div>

        <div v-if="modoPrueba" class="mb-6 border border-amber-500/60 bg-amber-500/10 p-4 text-sm text-amber-200">
            <strong class="text-amber-100">Modo de prueba:</strong> no se cobra dinero real.
            Paga con la tarjeta <span class="font-semibold tabular-nums">4242 4242 4242 4242</span>,
            cualquier fecha futura y cualquier CVC.
        </div>

        <p v-if="avisoRegreso" class="mb-6 border border-terror-borde p-4 text-sm">{{ avisoRegreso }}</p>

        <ApartadoActivo
            v-if="apartadoRef"
            :referencia="apartadoRef"
            @liberado="terminarApartado"
            @vencido="apartadoVencido"
            @terminado="terminarApartado"
        />

        <p v-if="cargando" class="py-16 text-center">Cargando recorridos…</p>
        <p v-else-if="errorCarga" class="panel p-6 text-center text-terror-rojoClaro">{{ errorCarga }}</p>

        <div v-else class="space-y-4">
            <!-- Sucursal: solo estorba si hay una sola -->
            <Paso v-if="sucursales.length > 1" :numero="1" titulo="Sucursal">
                <div class="grid gap-3 sm:grid-cols-2">
                    <button
                        v-for="s in sucursales" :key="s.id" type="button"
                        class="border p-4 text-left transition"
                        :class="sucursalId === s.id ? 'border-terror-rojo bg-terror-rojo/10' : 'border-terror-borde hover:border-terror-rojo'"
                        @click="sucursalId = s.id"
                    >
                        <span class="block font-semibold text-white">{{ s.nombre }}</span>
                        <span class="mt-1 block text-xs">{{ s.direccion }}</span>
                    </button>
                </div>
            </Paso>

            <Paso :numero="sucursales.length > 1 ? 2 : 1" titulo="Recorrido" :activo="!!sucursalId">
                <div v-if="recorridos.length" class="mb-6">
                    <p class="etiqueta-terror">Recorridos individuales</p>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <button
                            v-for="p in recorridos" :key="p.id" type="button"
                            class="border p-4 text-left transition"
                            :class="productoId === p.id ? 'border-terror-rojo bg-terror-rojo/10' : 'border-terror-borde hover:border-terror-rojo'"
                            @click="productoId = p.id"
                        >
                            <span class="block font-semibold text-white">{{ p.nombre }}</span>
                            <span class="mt-1 block text-xs">Hasta {{ p.capacidad }} personas · {{ p.duracion_minutos }} min</span>
                            <span class="mt-2 block font-semibold text-terror-rojoClaro"><span v-if="p.rangos_precio.length" class="text-xs font-normal text-terror-texto">desde </span>{{ dinero(p.rangos_precio.length ? p.precio_desde : p.precio) }} <span class="text-xs font-normal text-terror-texto">por persona</span></span>
                        </button>
                    </div>
                </div>

                <div v-if="paquetes.length">
                    <p class="etiqueta-terror">Paquetes</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <button
                            v-for="p in paquetes" :key="p.id" type="button"
                            class="border p-4 text-left transition"
                            :class="productoId === p.id ? 'border-terror-rojo bg-terror-rojo/10' : 'border-terror-borde hover:border-terror-rojo'"
                            @click="productoId = p.id"
                        >
                            <span class="block font-semibold text-white">{{ p.nombre }}</span>
                            <span class="mt-1 block text-xs">{{ p.recorridos.map(r => r.nombre).join(' · ') }}</span>
                            <span class="mt-1 block text-xs">Hasta {{ p.capacidad }} personas · {{ p.duracion_minutos }} min en total</span>
                            <span class="mt-2 block font-semibold text-terror-rojoClaro"><span v-if="p.rangos_precio.length" class="text-xs font-normal text-terror-texto">desde </span>{{ dinero(p.rangos_precio.length ? p.precio_desde : p.precio) }} <span class="text-xs font-normal text-terror-texto">por persona</span></span>
                        </button>
                    </div>
                </div>
            </Paso>

            <Paso :numero="sucursales.length > 1 ? 3 : 2" titulo="Fecha y horario" :activo="!!productoId">
                <template v-if="producto">
                    <div class="mb-5">
                        <label class="etiqueta-terror">Participantes</label>
                        <div class="flex items-center gap-3">
                            <button type="button" class="border border-terror-borde px-4 py-2 text-lg text-white"
                                    :disabled="personas <= 1" @click="personas--">−</button>
                            <span class="tabular w-10 text-center text-xl font-semibold text-white">{{ personas }}</span>
                            <button type="button" class="border border-terror-borde px-4 py-2 text-lg text-white"
                                    :disabled="personas >= capacidad" @click="personas++">+</button>
                            <span class="text-xs">máximo {{ capacidad }} en {{ producto.nombre }}</span>
                        </div>

                        <!-- El precio por persona baja (o sube) según el tamaño del grupo. -->
                        <div v-if="rangos.length" class="mt-3 flex flex-wrap gap-2 text-xs">
                            <span
                                v-for="r in rangos" :key="r.desde"
                                class="tabular border px-3 py-1.5"
                                :class="!descuento && personas >= r.desde && (r.hasta === null || personas <= r.hasta)
                                    ? 'border-terror-rojo bg-terror-rojo/10 text-white'
                                    : 'border-terror-borde'"
                            >
                                {{ etiquetaRango(r) }} {{ r.desde === 1 && r.hasta === 1 ? 'persona' : 'personas' }}: {{ dinero(r.precio) }} c/u
                            </span>
                        </div>
                    </div>

                    <div class="mb-5">
                        <label class="etiqueta-terror">Fecha</label>
                        <div class="flex gap-2 overflow-x-auto pb-2">
                            <button
                                v-for="d in diasDisponibles" :key="d" type="button"
                                class="slot shrink-0 whitespace-nowrap"
                                :class="fecha === d ? 'slot-activo' : ''"
                                @click="fecha = d"
                            >{{ fechaLarga(d) }}</button>
                        </div>
                        <p v-if="!diasDisponibles.length" class="text-xs text-terror-rojoClaro">
                            Esta sucursal no tiene días de operación configurados.
                        </p>
                    </div>

                    <div v-if="fecha && esPaquete">
                        <p v-if="buscandoHorarios" class="text-sm">Buscando horarios…</p>
                        <p v-else-if="avisoHorarios" class="text-sm text-terror-rojoClaro">{{ avisoHorarios }}</p>
                        <template v-else>
                            <p class="mb-4 text-xs">
                                Elige la hora de cada recorrido. Al elegir una te sugerimos la siguiente; puedes cambiarla.
                            </p>
                            <div v-for="(r, i) in recorridosDia" :key="r.id" class="mb-5 last:mb-0">
                                <label class="etiqueta-terror">{{ i + 1 }}. {{ r.nombre }}</label>
                                <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                                    <button
                                        v-for="h in r.horarios" :key="h.inicio" type="button"
                                        class="slot flex flex-col items-center"
                                        :class="horas[i] === h.inicio ? 'slot-activo' : ''"
                                        :disabled="!!chocaCon(i, h.inicio)"
                                        :title="chocaCon(i, h.inicio) ? `A esa hora estarán en ${chocaCon(i, h.inicio)}` : ''"
                                        @click="elegirHora(i, h.inicio)"
                                    >
                                        <span>{{ h.etiqueta }}</span>
                                        <span v-if="chocaCon(i, h.inicio)" class="text-[10px] font-normal">
                                            en {{ chocaCon(i, h.inicio) }}
                                        </span>
                                        <span v-else-if="h.lugares !== null" class="text-[10px] font-normal opacity-75">
                                            {{ h.lugares }} {{ h.lugares === 1 ? 'lugar' : 'lugares' }}
                                        </span>
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div v-else-if="fecha">
                        <label class="etiqueta-terror">Horario de inicio</label>
                        <p v-if="buscandoHorarios" class="text-sm">Buscando horarios…</p>
                        <p v-else-if="avisoHorarios" class="text-sm text-terror-rojoClaro">{{ avisoHorarios }}</p>
                        <div v-else class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                            <button
                                v-for="h in horarios" :key="h.inicio" type="button"
                                class="slot flex flex-col items-center" :class="horaElegida === h.inicio ? 'slot-activo' : ''"
                                @click="horaElegida = h.inicio"
                            >
                                <span>{{ h.etiqueta }}</span>
                                <span v-if="h.lugares !== null" class="text-[10px] font-normal opacity-75">
                                    {{ h.lugares }} {{ h.lugares === 1 ? 'lugar' : 'lugares' }}
                                </span>
                            </button>
                        </div>
                    </div>

                    <!-- Desde que elige el horario corre el reloj del apartado. -->
                    <p v-if="fecha && !horarioCompleto && !errorApartado" class="mt-4 text-xs">
                        Al elegir tu horario lo apartamos <span class="text-white">5 minutos</span> para que completes tus datos y pagues.
                    </p>
                    <p v-if="apartando" class="mt-4 text-sm text-white">Apartando tu horario…</p>
                    <p v-if="errorApartado" class="mt-4 border border-terror-rojo/50 bg-terror-rojo/10 px-4 py-3 text-sm text-terror-rojoClaro">
                        {{ errorApartado }}
                    </p>
                </template>
                <p v-else class="text-sm">Elige primero un recorrido.</p>
            </Paso>

            <Paso :numero="sucursales.length > 1 ? 4 : 3" titulo="Tus datos" :activo="horarioCompleto">
                <div class="grid gap-4 sm:grid-cols-2">
                    <!-- Campo trampa: fuera de pantalla, sin tabulación ni autocompletado. -->
                    <div aria-hidden="true" style="position:absolute; left:-10000px; width:1px; height:1px; overflow:hidden;">
                        <label>Sitio web <input v-model="trampa" type="text" name="sitio_web" tabindex="-1" autocomplete="off"></label>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="etiqueta-terror">Nombre completo</label>
                        <input v-model="cliente.nombre" type="text" class="campo-terror" placeholder="¿A nombre de quién?">
                    </div>
                    <CampoCorreo v-model="cliente.email" />
                    <CampoTelefono v-model="cliente.telefono" />

                    <div class="sm:col-span-2">
                        <label class="etiqueta-terror">Código de descuento <span class="normal-case">(opcional)</span></label>

                        <div v-if="descuento" class="flex items-center justify-between gap-3 border border-terror-rojo/60 bg-terror-rojo/10 px-4 py-3">
                            <span class="text-sm">
                                <span class="font-semibold text-white">{{ descuento.codigo }}</span>
                                · {{ descuento.porcentaje }}% de descuento
                            </span>
                            <button type="button" class="text-xs font-semibold uppercase tracking-[0.12em] text-terror-texto hover:text-white"
                                    @click="quitarCodigo">Quitar</button>
                        </div>

                        <div v-else class="flex gap-2">
                            <input
                                v-model="codigo" type="text" class="campo-terror uppercase"
                                placeholder="Si tienes uno"
                                @keyup.enter="aplicarCodigo"
                            >
                            <button type="button" class="btn-linea shrink-0 px-5"
                                    :disabled="validandoCodigo || !codigo.trim()" @click="aplicarCodigo">
                                {{ validandoCodigo ? '…' : 'Aplicar' }}
                            </button>
                        </div>

                        <p v-if="errorCodigo" class="mt-2 text-sm text-terror-rojoClaro">{{ errorCodigo }}</p>
                    </div>
                </div>
            </Paso>

            <!-- Resumen y pago -->
            <div class="panel p-5 sm:p-6">
                <h2 class="mb-4 text-lg font-semibold">Resumen</h2>

                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between gap-3">
                        <dt>Recorrido</dt>
                        <dd class="text-right text-white">{{ producto?.nombre || '—' }}</dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt>Cuándo</dt>
                        <dd class="text-right text-white">
                            <span v-if="fecha && esPaquete && itinerario.length">
                                {{ fechaLarga(fecha) }}
                                <span v-for="r in itinerario" :key="r.inicio + r.nombre" class="block text-xs text-terror-texto">
                                    {{ r.etiqueta }} · <span class="text-white">{{ r.nombre }}</span>
                                </span>
                            </span>
                            <span v-else-if="fecha && !esPaquete && horaElegida">
                                {{ fechaLarga(fecha) }}, {{ horarios.find(h => h.inicio === horaElegida)?.etiqueta }}
                            </span>
                            <span v-else>—</span>
                        </dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt>Participantes</dt>
                        <dd class="text-right text-white">{{ personas }}</dd>
                    </div>
                    <div v-if="producto" class="flex justify-between gap-3">
                        <dt>Precio por persona</dt>
                        <dd class="tabular text-right text-white">{{ dinero(precioPersona) }}</dd>
                    </div>
                    <div v-if="ahorro > 0" class="flex justify-between gap-3">
                        <dt>Subtotal</dt>
                        <dd class="tabular text-right text-white">{{ dinero(subtotal) }}</dd>
                    </div>
                    <div v-if="ahorro > 0" class="flex justify-between gap-3">
                        <dt>Descuento <span class="text-white">{{ descuento.codigo }}</span></dt>
                        <dd class="tabular text-right text-terror-rojoClaro">−{{ dinero(ahorro) }}</dd>
                    </div>
                    <div class="flex justify-between gap-3 border-t border-terror-borde pt-3 text-xl font-semibold">
                        <dt class="text-white">Total</dt>
                        <dd class="tabular text-terror-rojoClaro">{{ dinero(total) }}</dd>
                    </div>
                </dl>

                <p v-if="errorPago" class="mt-4 border border-terror-rojo/50 bg-terror-rojo/10 px-4 py-3 text-sm text-terror-rojoClaro">
                    {{ errorPago }}
                </p>

                <button type="button" class="btn-rojo mt-5 w-full" :disabled="!puedePagar || enviando" @click="pagar">
                    {{ enviando ? 'Llevándote al pago…' : `Pagar ${dinero(total)}` }}
                </button>

                <p class="mt-3 text-center text-xs">
                    Te llevamos a Stripe para completar el pago de forma segura.
                    El reloj de tu apartado sigue corriendo mientras pagas: si se acaba antes
                    de completar el pago, el pago se cancela y el horario se libera.
                </p>
            </div>
        </div>
    </div>
</template>
