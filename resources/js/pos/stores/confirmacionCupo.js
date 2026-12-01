import { defineStore } from 'pinia';

/**
 * Pregunta al cajero antes de meter un grupo donde no cabe.
 *
 * En mostrador se puede pasar del cupo o juntar grupos, pero no por descuido:
 * antes solo se pintaba un "8/8" diminuto y así entraron 9 personas a una sala
 * que la tienda ya había llenado. Esta tienda abre un solo diálogo (ModalSobrecupo,
 * montado en App.vue) con quién está ya en cada horario.
 *
 * Lo usan la elección de hora del carrito y, a través de conConfirmacionDeCupo(),
 * toda petición que el servidor rechace con 409 + `sobrecupo` (vender, mover,
 * cambiar de recorrido, ampliar). Lo confirmado se manda como
 * `sobrecupo_aceptado` con lo que el cajero vio; si cuando llega ya hay más gente
 * o el grupo creció, el servidor vuelve a preguntar.
 */
export const useConfirmacionCupo = defineStore('confirmacionCupo', {
    state: () => ({
        excesos: [],
        resolver: null,
    }),

    getters: {
        abierto: (state) => state.excesos.length > 0,
    },

    actions: {
        /** Muestra el diálogo y resuelve true si el cajero acepta. */
        pedir(excesos) {
            // Si hubiera uno abierto, se da por cancelado.
            this.resolver?.(false);

            return new Promise((resolve) => {
                this.excesos = excesos;
                this.resolver = resolve;
            });
        },

        responder(acepta) {
            const resolver = this.resolver;
            this.excesos = [];
            this.resolver = null;
            resolver?.(acepta);
        },
    },
});

/** El cajero decidió no juntar grupos: la operación no se hizo y no es un error. */
export class CupoNoConfirmado extends Error {
    constructor() {
        super('No se registró: el horario no tenía lugar y no se confirmó.');
        this.name = 'CupoNoConfirmado';
    }
}

/** Lo que se manda al servidor para cada exceso que el cajero aceptó. */
export function aceptacionDe(exceso) {
    return {
        producto_id: exceso.producto_id,
        inicio: exceso.inicio,
        ocupados: exceso.ocupados,
        personas: exceso.personas,
    };
}

/**
 * Ejecuta `intento(aceptados)`. Si el servidor responde que algún horario se
 * pasa del cupo o junta grupos, pregunta al cajero y, si acepta, lo reintenta
 * con esa confirmación. Puede volver a preguntar si mientras tanto llegó más
 * gente. Si el cajero no acepta lanza CupoNoConfirmado.
 */
export async function conConfirmacionDeCupo(intento, aceptados = []) {
    const confirmacion = useConfirmacionCupo();
    let acumulados = [...aceptados];

    // Tope de vueltas: cada una necesita que el cajero vuelva a aceptar, así que
    // solo se repite si la ocupación cambia entre confirmar y registrar.
    for (let vuelta = 0; vuelta < 5; vuelta++) {
        try {
            return await intento(acumulados);
        } catch (e) {
            const excesos = e?.estado === 409 ? e.datos?.sobrecupo : null;
            if (!excesos?.length) throw e;

            if (!(await confirmacion.pedir(excesos))) throw new CupoNoConfirmado();

            acumulados = [...acumulados, ...excesos.map(aceptacionDe)];
        }
    }

    throw new Error('La ocupación del horario siguió cambiando. Vuelve a intentarlo.');
}
