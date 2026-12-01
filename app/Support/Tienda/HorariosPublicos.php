<?php

namespace App\Support\Tienda;

use App\Models\Producto;
use App\Models\Sucursal;
use App\Scopes\SucursalFilterScope;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Horarios de una sucursal tal como los ve el público en la pantalla del
 * mostrador (/horarios/{slug}).
 *
 * La respuesta se arma por LISTA BLANCA: se copian campos con nombre y nunca se
 * reenvía lo que devuelve Disponibilidad. Sus tramos traen `grupos` (nombre del
 * cliente, personas y si compró en mostrador o en línea) para que el POS confirme
 * el sobrecupo; si mañana se le agrega otro campo, no debe llegar solo a una
 * pantalla frente a los clientes.
 *
 * Tampoco se manda la ocupación exacta: solo "disponible", "últimos N lugares"
 * (N <= UMBRAL_ULTIMOS) o "lleno". El número de lugares viaja únicamente con
 * `ultimos`.
 *
 * La ocupación es la misma que usan la tienda y el POS (reservas confirmadas más
 * apartados web vigentes), con anticipación 0 como en mostrador: el cliente está
 * en la taquilla y puede comprar la salida que viene.
 */
class HorariosPublicos
{
    /** Con estos lugares o menos (y alguien ya dentro) la salida se anuncia como "últimos". */
    public const UMBRAL_ULTIMOS = 3;

    /** Días que se pueden consultar, contando hoy. */
    public const DIAS_ADELANTE = 14;

    public const DISPONIBLE = 'disponible';
    public const ULTIMOS = 'ultimos';
    public const LLENO = 'lleno';
    public const NO_SALE = 'no_sale';

    /**
     * Recorridos sueltos que la sucursal vende en línea. Los paquetes no van como
     * columna: cada recorrido de un paquete se elige a su propia hora, así que la
     * disponibilidad de los recorridos sueltos ya lo dice todo.
     *
     * Sucursal explícita y sin el scope ambiental: si en el navegador de la
     * tableta alguien entró al panel, el scope filtraría por la sucursal elegida
     * ahí. vendibleEnLinea() excluye los borrados por su cuenta.
     */
    public static function recorridos(Sucursal $sucursal): Collection
    {
        return Producto::query()
            ->withoutGlobalScope(SucursalFilterScope::class)
            ->vendibleEnLinea()
            ->where('tipo', 'tour')
            ->where('sucursal_id', $sucursal->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Días entre $desde y los DIAS_ADELANTE siguientes en que la sucursal abre.
     *
     * @return array<int, string> ['2026-12-03', ...]
     */
    public static function diasQueAbre(Sucursal $sucursal, CarbonInterface $desde): array
    {
        $dias = [];

        for ($i = 0; $i < self::DIAS_ADELANTE; $i++) {
            $dia = $desde->copy()->startOfDay()->addDays($i);

            if (Disponibilidad::rejillaDelDia($sucursal, $dia) !== []) {
                $dias[] = $dia->toDateString();
            }
        }

        return $dias;
    }

    /**
     * Filas (horas) y estado de cada recorrido en ellas.
     *
     * Las filas son las horas en que sale al menos un recorrido; si en una fila
     * uno no sale (por ejemplo, ya no termina antes del cierre con su duración),
     * va como `no_sale`.
     */
    public static function delDia(Sucursal $sucursal, CarbonInterface $fecha): array
    {
        $fecha = Carbon::parse($fecha->toDateString());
        $recorridos = self::recorridos($sucursal);

        // toBase(): sobre una colección vacía de Eloquent, map() no degrada a
        // colección base y unique() acabaría llamando getKey() (ver CLAUDE.md).
        $porRecorrido = $recorridos->toBase()->mapWithKeys(fn (Producto $recorrido) => [
            $recorrido->id => collect(Disponibilidad::paraProducto($recorrido, $sucursal, $fecha, 0, null))
                ->keyBy('inicio'),
        ]);

        $horas = $porRecorrido
            ->flatMap(fn (Collection $salidas) => $salidas->map(fn ($s) => [
                'inicio' => $s['inicio'],
                'etiqueta' => $s['etiqueta'],
            ])->values())
            ->unique('inicio')
            ->sortBy('inicio')
            ->values();

        return [
            'abre' => Disponibilidad::rejillaDelDia($sucursal, $fecha) !== [],
            'intervalo_minutos' => Disponibilidad::intervaloDe($sucursal, $fecha),
            'recorridos' => $recorridos->map(fn (Producto $r) => [
                'id' => $r->id,
                'nombre' => $r->descripcion,
                'duracion_minutos' => $r->duracion_minutos ? (int) $r->duracion_minutos : null,
            ])->values()->all(),
            'horarios' => $horas->map(fn ($hora) => [
                'inicio' => $hora['inicio'],
                'etiqueta' => $hora['etiqueta'],
                'recorridos' => $recorridos->map(fn (Producto $r) => ['id' => $r->id] + self::estado(
                    $r,
                    $porRecorrido->get($r->id)->get($hora['inicio'])
                ))->values()->all(),
            ])->all(),
        ];
    }

    /**
     * @param  array|null  $salida  Lo que devolvió Disponibilidad para esa hora, o null si no sale.
     * @return array{estado: string, lugares: ?int}
     */
    private static function estado(Producto $recorrido, ?array $salida): array
    {
        if ($salida === null) {
            return ['estado' => self::NO_SALE, 'lugares' => null];
        }

        $lugares = $salida['lugares'];

        // Sin capacidad capturada no hay con qué contar.
        if ($lugares === null) {
            return ['estado' => self::DISPONIBLE, 'lugares' => null];
        }

        if ($lugares <= 0) {
            return ['estado' => self::LLENO, 'lugares' => 0];
        }

        // Una sala de un solo grupo entra completa o no entra: nunca lleva número.
        if ($recorrido->un_grupo_por_horario) {
            return ['estado' => self::DISPONIBLE, 'lugares' => null];
        }

        // "Últimos" solo si ya hay alguien: un recorrido chico vacío no está por llenarse.
        $capacidad = (int) $recorrido->capacidad;

        if ($lugares <= self::UMBRAL_ULTIMOS && $lugares < $capacidad) {
            return ['estado' => self::ULTIMOS, 'lugares' => $lugares];
        }

        return ['estado' => self::DISPONIBLE, 'lugares' => null];
    }
}
