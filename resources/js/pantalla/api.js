/**
 * Cliente de la pantalla de horarios. Público y de solo lectura: sin token ni
 * sesión. La URL ya trae la sucursal (meta `pantalla-api` del blade).
 */
const URL_API = document.querySelector('meta[name="pantalla-api"]')?.content || '';

export class ErrorPantalla extends Error {
    constructor(mensaje, estado) {
        super(mensaje);
        this.estado = estado;
    }
}

export async function horarios(fecha = null) {
    const consulta = fecha ? `?${new URLSearchParams({ fecha })}` : '';
    const respuesta = await fetch(`${URL_API}${consulta}`, {
        headers: { Accept: 'application/json' },
        cache: 'no-store',
    });

    let datos = null;
    try { datos = await respuesta.json(); } catch (e) { datos = null; }

    if (!respuesta.ok) {
        throw new ErrorPantalla(datos?.error || 'No se pudieron cargar los horarios.', respuesta.status);
    }

    return datos;
}
