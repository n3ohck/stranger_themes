<?php

namespace App\Support\Caja;

use App\Models\Apertura;
use App\Models\Corte;
use App\Models\Egreso;
use App\Models\EmpleadoPago;
use App\Models\Venta;
use App\Models\VentaPago;
use App\Scopes\SucursalFilterScope;
use Carbon\Carbon;

/**
 * Números de un turno de caja: el precorte del POS, el ticket de corte y el
 * listado de cortes del panel salen de aquí, para que muestren lo mismo.
 *
 * Antes el panel calculaba por su cuenta: sumaba los pagos a empleados de todas
 * las sucursales, tomaba días completos en lugar del turno y dejaba fuera las
 * ventas en línea de la ganancia, así que no coincidía con el ticket impreso.
 *
 * Todo filtra por sucursal de forma explícita: en el panel el usuario puede
 * estar viendo otra sucursal, y el scope ambiental no sirve para eso.
 */
class ResumenCorte
{
    /**
     * Cálculo del turno a partir de lo vendido. Lo usa el POS antes de cerrar.
     *
     * @param  Carbon|string|null  $hasta  Permite recalcular un turno ya cerrado.
     */
    public static function precorte(Apertura $apertura, int $sucursalId, $hasta = null): array
    {
        $desde = Carbon::parse($apertura->created_at);
        $hasta = $hasta ? Carbon::parse($hasta) : Carbon::now();

        $ventas = Venta::query()
            ->withoutGlobalScope(\App\Scopes\SucursalFilterScope::class)
            ->where('apertura_id', $apertura->id)
            ->with('pagos')
            ->get();

        $activas = $ventas->where('estatus', 'activo');
        $pagos = $activas->pluck('pagos')->flatten();

        // El cambio entregado sale del cajón, así que el efectivo neto del turno
        // es lo recibido menos lo devuelto.
        $efectivoRecibido = (float) $pagos->where('tipo', 'efectivo')->sum('monto');
        $cambioEntregado = (float) $pagos->sum('cambio');
        $efectivoNeto = $efectivoRecibido - $cambioEntregado;
        $tarjeta = (float) $pagos->where('tipo', 'tarjeta')->sum('monto');
        $transferencia = (float) $pagos->where('tipo', 'transferencia')->sum('monto');

        // Las ventas del sitio web no pasan por este cajón, pero son venta del
        // turno: entran al total vendido. Cuentan por la hora de su primera visita,
        // no por cuándo se compraron.
        $enLinea = self::enLinea($apertura, $sucursalId, $hasta);

        $salidas = self::salidas($apertura->id, $sucursalId, $desde, $hasta);

        // Solo los capturados en este turno: los del panel exigen la imagen al
        // registrarse, y el POS la sube después de imprimir el ticket.
        $pagosSinFirma = EmpleadoPago::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('apertura_id', $apertura->id)
            ->where('estatus', 'activo')
            ->where(fn ($query) => $query->whereNull('imagen')->orWhere('imagen', ''))
            ->count();

        $fondoInicial = (float) $apertura->monto_apertura;
        $efectivoEsperado = $fondoInicial + $efectivoNeto - $salidas['egresos'] - $salidas['pagos_empleados'];
        $totalMostrador = (float) $activas->sum('total');
        $descuentosMostrador = (float) $activas->sum('descuento');
        $online = $enLinea['monto'];
        $onlineCancelado = $enLinea['monto_cancelado'];
        // Lo cobrado en el turno, se cobre como se cobre. Las ventas en línea que
        // ya entraron a un corte anterior y se cancelaron en este turno se restan
        // aquí: el corte cerrado no se reescribe.
        $ingresos = $efectivoNeto + $tarjeta + $transferencia + $online - $onlineCancelado;

        return [
            'apertura' => [
                'id' => $apertura->id,
                'fondo_inicial' => $fondoInicial,
                'abierta_en' => (string) $apertura->created_at,
            ],
            'periodo' => [
                'desde' => $desde->toDateTimeString(),
                'hasta' => $hasta->toDateTimeString(),
                'en_linea_desde' => $enLinea['desde']->toDateTimeString(),
            ],
            'ventas' => [
                // Tickets de mostrador; las ventas en línea se cuentan aparte.
                'cantidad' => $activas->count(),
                'canceladas' => $ventas->where('estatus', 'cancelado')->count(),
                'cantidad_en_linea' => $enLinea['cantidad'],
                'canceladas_en_linea' => $enLinea['canceladas'],
                // Total vendido = mostrador + en línea − en línea cancelado de cortes
                // anteriores. Es lo que se guarda en cortes.total.
                'total' => round($totalMostrador + $online - $onlineCancelado, 2),
                'total_mostrador' => round($totalMostrador, 2),
                'descuentos' => round($descuentosMostrador + $enLinea['descuentos'], 2),
                'descuentos_en_linea' => round($enLinea['descuentos'], 2),
                'efectivo' => round($efectivoNeto, 2),
                'efectivo_recibido' => round($efectivoRecibido, 2),
                'cambio_entregado' => round($cambioEntregado, 2),
                'tarjeta' => round($tarjeta, 2),
                'transferencia' => round($transferencia, 2),
                'online' => round($online, 2),
                'online_cancelado' => round($onlineCancelado, 2),
            ],
            'salidas' => $salidas + [
                'total' => round($salidas['egresos'] + $salidas['pagos_empleados'], 2),
            ],
            'caja' => [
                'efectivo_esperado' => round($efectivoEsperado, 2),
            ],
            'resultado' => [
                'ingresos' => round($ingresos, 2),
                'ganancia' => self::ganancia($ingresos, $salidas),
            ],
            'pendientes' => [
                'pagos_sin_firma' => $pagosSinFirma,
            ],
        ];
    }

    /**
     * Desde cuándo cuentan las ventas en línea de un turno: el último cierre de
     * corte de la sucursal antes de $hasta, o la apertura si no hay ninguno.
     *
     * No se usa el día calendario porque hay días con dos o tres turnos y la
     * venta se contaría en todos. Con cortes consecutivos cada venta en línea cae
     * en exactamente uno: el primero que se cierra después de su visita. Si la
     * caja cierra antes de una visita y ese día no se abre otra, la venta entra
     * en el siguiente corte de la sucursal.
     *
     * Se toma el último cierre antes de $hasta y no antes de que abriera esta
     * caja: con dos cajas abiertas a la vez en la sucursal (o una que se quedó
     * abierta días), la que cierra después volvía a contar las ventas en línea
     * que ya había contado la otra.
     */
    public static function inicioEnLinea(Apertura $apertura, int $sucursalId, $hasta = null): Carbon
    {
        return self::cierreAnterior($apertura, $sucursalId, $hasta) ?? Carbon::parse($apertura->created_at);
    }

    /** Cierre del corte anterior de la sucursal, sin contar el de esta apertura. */
    private static function cierreAnterior(Apertura $apertura, int $sucursalId, $hasta = null): ?Carbon
    {
        $cierre = Corte::query()
            ->withoutGlobalScope(SucursalFilterScope::class)
            ->where('sucursal_id', $sucursalId)
            ->where('apertura_id', '!=', $apertura->id)
            ->where('fecha_final', '<', $hasta ? Carbon::parse($hasta) : Carbon::now())
            ->max('fecha_final');

        return $cierre ? Carbon::parse($cierre) : null;
    }

    /**
     * Ventas del sitio web que cuentan en un turno.
     *
     * El monto es lo cobrado (venta_pagos.monto tipo online), no ventas.total: el
     * sitio anterior guardaba ahí el total bruto (antes del descuento) y la tienda
     * nueva el neto.
     *
     * Se toman las que estaban activas en $hasta: al recalcular un corte cerrado,
     * una cancelación posterior no cambia lo que ese corte contó. Esa cancelación
     * se resta en el corte de la ventana en que ocurre (monto_cancelado), si la
     * venta ya había entrado activa en un corte anterior.
     *
     * @return array{desde: Carbon, cantidad: int, monto: float, descuentos: float, canceladas: int, monto_cancelado: float}
     */
    public static function enLinea(Apertura $apertura, int $sucursalId, $hasta = null): array
    {
        $hasta = $hasta ? Carbon::parse($hasta) : Carbon::now();
        $cierreAnterior = self::cierreAnterior($apertura, $sucursalId, $hasta);
        $desde = $cierreAnterior ?? Carbon::parse($apertura->created_at);

        $contadas = Venta::query()
            ->enLineaConVisitaEntre($sucursalId, $desde, $hasta)
            ->activaAl($hasta)
            ->get(['ventas.id', 'ventas.descuento']);

        // Sin un corte anterior no hay nada contado que restar.
        $canceladas = $cierreAnterior
            ? Venta::query()
                ->enLineaCanceladaEntre($sucursalId, $cierreAnterior, $cierreAnterior, $hasta)
                ->pluck('ventas.id')
            : collect();

        return [
            'desde' => $desde,
            'cantidad' => $contadas->count(),
            'monto' => self::cobradoEnLinea($contadas->pluck('id')->all()),
            'descuentos' => round((float) $contadas->sum('descuento'), 2),
            'canceladas' => $canceladas->count(),
            'monto_cancelado' => self::cobradoEnLinea($canceladas->all()),
        ];
    }

    /** Lo cobrado en línea de unas ventas. */
    public static function cobradoEnLinea(array $ventaIds): float
    {
        if (! $ventaIds) {
            return 0.0;
        }

        return round((float) VentaPago::query()
            ->where('tipo', 'online')
            ->whereIn('venta_id', $ventaIds)
            ->sum('monto'), 2);
    }

    /**
     * Dinero que salió de la caja en el turno.
     *
     * Los movimientos capturados en el POS traen apertura_id y cuentan en su turno
     * sin importar la fecha declarada. Los capturados desde el panel no pertenecen
     * a ninguna caja, así que se cuentan por ventana. Todo egreso del POS es en
     * efectivo, así que no se separan por forma de pago.
     *
     * @return array{egresos: float, pagos_empleados: float}
     */
    public static function salidas(?int $aperturaId, int $sucursalId, Carbon $desde, Carbon $hasta): array
    {
        $delTurno = function ($query, string $columnaFecha) use ($aperturaId, $desde, $hasta) {
            $query->where(function ($query) use ($aperturaId, $desde, $hasta, $columnaFecha) {
                if ($aperturaId) {
                    $query->where('apertura_id', $aperturaId);
                }

                $query->orWhere(fn ($sinCaja) => $sinCaja
                    ->whereNull('apertura_id')
                    ->whereBetween($columnaFecha, [$desde, $hasta]));
            });
        };

        $egresos = Egreso::query()
            ->withoutGlobalScope(SucursalFilterScope::class)
            ->where('sucursal_id', $sucursalId)
            ->where('estatus', 'activo')
            ->tap(fn ($query) => $delTurno($query, 'fecha_pago'))
            ->sum('monto');

        // EmpleadoPago no guarda sucursal: la hereda del empleado. Su scope global
        // es un closure que sigue la sucursal activa del usuario, así que se quita
        // (con él se va el de SoftDeletes, que se repone a mano).
        $pagosEmpleados = EmpleadoPago::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('estatus', 'activo')
            // El empleado también se filtra por la sucursal activa: se quita para
            // que mande la sucursal explícita del corte.
            ->whereHas('empleado', fn ($empleado) => $empleado
                ->withoutGlobalScope(SucursalFilterScope::class)
                ->where('sucursal_id', $sucursalId))
            ->tap(fn ($query) => $delTurno($query, 'created_at'))
            ->sum('monto');

        return [
            'egresos' => round((float) $egresos, 2),
            'pagos_empleados' => round((float) $pagosEmpleados, 2),
        ];
    }

    /**
     * Ganancia: todo lo que entró, se cobre como se cobre, menos lo que salió. A
     * diferencia del arqueo no cuenta el fondo, que no es venta.
     */
    public static function ganancia(float $ingresos, array $salidas): float
    {
        return round($ingresos - $salidas['egresos'] - $salidas['pagos_empleados'], 2);
    }

    /**
     * Un corte ya cerrado, con la misma forma que el ticket impreso. Las ventas
     * salen de lo que quedó guardado al cerrar; las salidas se recalculan con la
     * misma regla del precorte.
     */
    public static function deCorte(Corte $corte, ?array $precorte = null): array
    {
        $apertura = $corte->apertura_id
            ? Apertura::query()->withoutGlobalScopes()->find($corte->apertura_id)
            : null;

        if (! $precorte && $apertura) {
            $precorte = self::precorte($apertura, (int) $corte->sucursal_id, $corte->fecha_final);
        }

        $salidas = $corte->salidas();
        $ingresos = $corte->ingresos();
        $online = (float) $corte->total_online;
        $onlineCancelado = (float) $corte->online_cancelado;

        $contado = (float) $corte->total_caja;
        $fondoInicial = $apertura ? (float) $apertura->monto_apertura : null;
        $esperado = $fondoInicial === null
            ? null
            : round($fondoInicial + (float) $corte->efectivo - $salidas['egresos'] - $salidas['pagos_empleados'], 2);

        return [
            'id' => $corte->id,
            'sucursal' => optional($corte->sucursal)->razon_social,
            'cajero' => optional($corte->user)->nombre_completo,
            'fecha_inicio' => (string) $corte->fecha_inicio,
            'fecha_final' => (string) $corte->fecha_final,
            // Total vendido: mostrador + en línea − en línea cancelado de cortes
            // anteriores. Los cortes anteriores al POS nuevo ya guardaban así el total.
            'total' => (float) $corte->total,
            'total_mostrador' => round((float) $corte->total - $online + $onlineCancelado, 2),
            'efectivo' => (float) $corte->efectivo,
            'tarjeta' => (float) $corte->tarjeta,
            'transferencia' => (float) $corte->transferencia,
            'online' => $online,
            'online_cancelado' => $onlineCancelado,
            'fondo_inicial' => $fondoInicial,
            'egresos' => $salidas['egresos'],
            'pagos_empleados' => $salidas['pagos_empleados'],
            'ingresos' => round($ingresos, 2),
            'ganancia' => self::ganancia($ingresos, $salidas),
            'efectivo_contado' => $contado,
            'fondo_final' => (float) $corte->fondo_final,
            'efectivo_esperado' => $esperado,
            'diferencia' => $esperado === null ? null : round($contado - $esperado, 2),
            'detalle' => $precorte,
        ];
    }
}
