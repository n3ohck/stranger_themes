<?php

namespace App\Support\Tienda;

use App\Models\CompraPendiente;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Sucursal;
use App\Scopes\SucursalFilterScope;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Calcula qué horarios se pueden vender y cuántos lugares les quedan.
 *
 * Un horario se comparte entre grupos: si una pareja tiene las 17:00 de Winchester
 * y llegan tres amigos, entran los cinco juntos. La ocupación se cuenta en
 * personas (reservas confirmadas más compras web apartadas) contra la capacidad
 * del recorrido.
 *
 * El cupo solo se hace respetar en el sitio web. En mostrador se puede meter más
 * gente: llegan 10 niños a un recorrido de 8 que sí caben, y hay que poder
 * registrarlos y pasarlos juntos. Por eso paraProducto() recibe las personas del
 * grupo, o null para no filtrar por cupo.
 *
 * Un paquete ocupa un tramo por cada recorrido que incluye, encadenados uno tras
 * otro. En línea solo se ofrece una hora de inicio si el grupo cabe en TODOS sus
 * tramos y terminan antes del cierre.
 *
 * Un recorrido con `un_grupo_por_horario` (las salas de escape) no se comparte:
 * en cuanto una salida tiene gente le quedan cero lugares para la tienda. En
 * mostrador sigue sin bloquear, pero excesos() le dice al POS qué grupos hay para
 * que el cajero confirme antes de juntarlos o de pasarse del cupo.
 */
class Disponibilidad
{
    /**
     * Intervalo por omisión, solo para sucursales que todavía no lo tienen capturado.
     * El valor real sale de cada día del horario de la sucursal, porque una sucursal
     * puede sacar recorridos cada 30 minutos y otra cada hora.
     */
    public const INTERVALO_POR_OMISION = 30;

    /** Margen mínimo para poder comprar un horario de hoy. */
    public const ANTICIPACION_MINUTOS = 60;

    /**
     * Cada tramo trae su capacidad y cuántas personas lleva ya; `lugares` es lo
     * que le queda al tramo más lleno (null si ningún recorrido tiene capacidad).
     *
     * @param  int|null  $personas  Tamaño del grupo. Con null no se filtra por cupo
     *                              (mostrador); con un número solo se devuelven los
     *                              horarios donde el grupo cabe en todos los tramos.
     * @param  int|null  $ignorarPendiente  Apartado que no cuenta como ocupación: el
     *                              del propio cliente, que si no le haría desaparecer
     *                              de la lista el horario que tiene apartado.
     * @return array<int, array{inicio: string, etiqueta: string, lugares: ?int, tramos: array}>
     */
    public static function paraProducto(
        Producto $producto,
        Sucursal $sucursal,
        CarbonInterface $fecha,
        ?int $anticipacionMinutos = null,
        ?int $personas = 1,
        ?int $ignorarPendiente = null
    ): array {
        $recorridos = self::recorridosDe($producto);

        if ($recorridos->isEmpty()) {
            return [];
        }

        $jornada = self::jornadaDe($sucursal, $fecha);

        if (! $jornada) {
            return []; // La sucursal no abre ese día.
        }

        [$apertura, $cierre, $intervalo] = $jornada;

        $ocupacion = self::ocupacion($sucursal, $recorridos->pluck('id')->all(), $fecha, $ignorarPendiente);
        // El sitio web exige margen para que nadie compre una salida inminente.
        // El mostrador vende la siguiente salida, así que ahí se pasa 0.
        $minimo = Carbon::now()->addMinutes($anticipacionMinutos ?? self::ANTICIPACION_MINUTOS);

        $disponibles = [];

        for ($inicio = $apertura->copy(); $inicio < $cierre; $inicio->addMinutes($intervalo)) {
            if ($inicio->lt($minimo)) {
                continue;
            }

            $tramos = self::armarTramos($recorridos, $inicio, $intervalo, $ocupacion);

            // El último recorrido tiene que terminar antes del cierre.
            //
            // Se suma su duración real, no el intervalo: el intervalo es cada cuánto
            // sale un recorrido, no cuánto dura. Con salidas cada hora y recorridos de
            // 25 minutos, la salida de las 21:30 termina 21:55 y es perfectamente
            // vendible; calcularlo con el intervalo la descartaba sin razón.
            $duracionUltimo = (int) ($recorridos->last()->duracion_minutos ?: $intervalo);

            $fin = $inicio->copy()
                ->addMinutes($intervalo * ($recorridos->count() - 1))
                ->addMinutes($duracionUltimo);

            if ($fin->gt($cierre)) {
                break;
            }

            $lugares = self::lugaresDe($tramos);

            if ($personas !== null && $lugares !== null && $lugares < $personas) {
                continue;
            }

            $disponibles[] = [
                'inicio' => $inicio->format('H:i'),
                'etiqueta' => $inicio->format('g:i a'),
                'lugares' => $lugares,
                'tramos' => $tramos,
            ];
        }

        return $disponibles;
    }

    /**
     * ¿Sigue cabiendo el grupo en estos tramos? Se vuelve a preguntar justo antes
     * de apartar, porque entre que el cliente eligió y llegó a pagar otros pudieron
     * llenar el horario. Solo lo usa el sitio web: el mostrador puede pasarse.
     */
    public static function tramosConCupo(Sucursal $sucursal, array $tramos, int $personas, ?int $ignorarPendiente = null): bool
    {
        if (empty($tramos)) {
            return false;
        }

        $productos = Producto::query()
            ->withoutGlobalScope(SucursalFilterScope::class)
            ->whereIn('id', collect($tramos)->pluck('producto_id')->unique())
            ->get(['id', 'capacidad', 'un_grupo_por_horario'])
            ->keyBy('id');

        return collect($tramos)->every(function ($tramo) use ($sucursal, $productos, $personas, $ignorarPendiente) {
            $producto = $productos->get($tramo['producto_id']);
            $capacidad = (int) optional($producto)->capacidad;
            $unGrupo = (bool) optional($producto)->un_grupo_por_horario;

            if ($capacidad <= 0 && ! $unGrupo) {
                return true;
            }

            $ocupacion = self::ocupacion($sucursal, [$tramo['producto_id']], Carbon::parse($tramo['inicio']), $ignorarPendiente);
            $ocupados = ($ocupacion[$tramo['producto_id'] . '|' . $tramo['inicio']] ?? self::VACIO)['personas'];

            if ($unGrupo && $ocupados > 0) {
                return false;
            }

            return $capacidad <= 0 || $ocupados + $personas <= $capacidad;
        });
    }

    /**
     * Recorridos que componen el producto, en orden. Un tour es uno solo; un paquete
     * son los de su columna `tours`.
     */
    public static function recorridosDe(Producto $producto): Collection
    {
        if ($producto->tipo === 'tour') {
            return collect([$producto]);
        }

        if ($producto->tipo !== 'tour_paquete') {
            return collect();
        }

        $ids = collect($producto->tours ?? [])
            ->pluck('producto_id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values();

        $porId = Producto::query()->whereIn('id', $ids)->get()->keyBy('id');

        // Se conserva el orden declarado en el paquete, que es el orden del recorrido.
        return $ids->map(fn ($id) => $porId->get($id))->filter()->values();
    }

    private static function armarTramos(Collection $recorridos, CarbonInterface $inicio, int $intervalo, array $ocupacion): array
    {
        return $recorridos->values()->map(function (Producto $recorrido, int $i) use ($inicio, $intervalo, $ocupacion) {
            $cuando = $inicio->copy()->addMinutes($intervalo * $i)->format('Y-m-d H:i:s');

            $ocupado = $ocupacion[$recorrido->id . '|' . $cuando] ?? self::VACIO;

            return [
                'producto_id' => $recorrido->id,
                'producto' => $recorrido->descripcion,
                'inicio' => $cuando,
                'capacidad' => $recorrido->capacidad ? (int) $recorrido->capacidad : null,
                'un_grupo' => (bool) $recorrido->un_grupo_por_horario,
                'ocupados' => $ocupado['personas'],
                'grupos' => $ocupado['grupos'],
            ];
        })->all();
    }

    /**
     * Lugares del tramo más lleno; null si ninguno tiene capacidad capturada.
     * Un tramo de un solo grupo que ya tiene gente cuenta como lleno.
     */
    private static function lugaresDe(array $tramos): ?int
    {
        $lugares = collect($tramos)
            ->filter(fn ($tramo) => $tramo['capacidad'] || ($tramo['un_grupo'] && $tramo['ocupados'] > 0))
            ->map(fn ($tramo) => $tramo['un_grupo'] && $tramo['ocupados'] > 0
                ? 0
                : $tramo['capacidad'] - $tramo['ocupados']);

        return $lugares->isEmpty() ? null : max(0, $lugares->min());
    }

    /**
     * Tramos donde el grupo no cabe: se pasaría de la capacidad, o el recorrido es
     * de un solo grupo y ya hay otro. Cada exceso trae los grupos que ya están,
     * para que el cajero vea a quién juntaría antes de confirmar.
     *
     * @param  array  $tramos  [['producto_id' => int, 'inicio' => 'Y-m-d H:i:s', 'personas' => int], ...]
     *                         Tramos repetidos (dos líneas al mismo horario) se suman.
     * @param  array  $ignorarReservas  Reservaciones que no cuentan como ocupación: la
     *                         que se está moviendo o ampliando, que no choca consigo misma.
     * @return array<int, array{producto_id: int, producto: string, inicio: string, capacidad: ?int, un_grupo: bool, ocupados: int, personas: int, grupos: array}>
     */
    public static function excesos(Sucursal $sucursal, array $tramos, array $ignorarReservas = []): array
    {
        $pedidos = collect($tramos)
            ->map(fn ($t) => [
                'producto_id' => (int) $t['producto_id'],
                'inicio' => Carbon::parse($t['inicio'])->format('Y-m-d H:i:s'),
                'personas' => max(1, (int) $t['personas']),
            ])
            ->groupBy(fn ($t) => $t['producto_id'] . '|' . $t['inicio'])
            ->map(fn ($grupo) => $grupo->first() + ['total' => $grupo->sum('personas')]);

        if ($pedidos->isEmpty()) {
            return [];
        }

        $productos = Producto::query()
            ->withoutGlobalScope(SucursalFilterScope::class)
            ->whereIn('id', $pedidos->pluck('producto_id')->unique())
            ->get()
            ->keyBy('id');

        $excesos = [];

        // preserveKeys: la llave "producto|inicio" es la misma de ocupacion().
        foreach ($pedidos->groupBy(fn ($t) => substr($t['inicio'], 0, 10), true) as $dia => $delDia) {
            $ocupacion = self::ocupacion(
                $sucursal,
                $delDia->pluck('producto_id')->unique()->values()->all(),
                Carbon::parse($dia),
                null,
                $ignorarReservas
            );

            foreach ($delDia as $clave => $pedido) {
                $producto = $productos->get($pedido['producto_id']);

                if (! $producto) {
                    continue;
                }

                $ocupado = $ocupacion[$clave] ?? self::VACIO;
                $capacidad = $producto->capacidad ? (int) $producto->capacidad : null;
                $unGrupo = (bool) $producto->un_grupo_por_horario;

                $sePasa = $capacidad && $ocupado['personas'] + $pedido['total'] > $capacidad;
                $junta = $unGrupo && $ocupado['personas'] > 0;

                if ($sePasa || $junta) {
                    $excesos[] = [
                        'producto_id' => $producto->id,
                        'producto' => $producto->descripcion,
                        'inicio' => $pedido['inicio'],
                        'capacidad' => $capacidad,
                        'un_grupo' => $unGrupo,
                        'ocupados' => $ocupado['personas'],
                        'personas' => $pedido['total'],
                        'grupos' => $ocupado['grupos'],
                    ];
                }
            }
        }

        return $excesos;
    }

    /** Ocupación de un horario sin nadie. */
    private const VACIO = ['personas' => 0, 'grupos' => []];

    /**
     * Quién ocupa cada horario, por clave "producto|fecha hora": reservas
     * confirmadas más los apartados de compras web que aún están en proceso de
     * pago. Cada grupo trae nombre, personas y de dónde viene, para que el POS
     * pueda decirle al cajero a quién juntaría.
     *
     * @return array<string, array{personas: int, grupos: array<int, array{nombre: string, personas: int, origen: string}>}>
     */
    private static function ocupacion(
        Sucursal $sucursal,
        array $productoIds,
        CarbonInterface $fecha,
        ?int $ignorarPendiente = null,
        array $ignorarReservas = []
    ): array {
        $desde = $fecha->copy()->startOfDay();
        $hasta = $fecha->copy()->endOfDay();
        $porClave = [];

        $sumar = function (string $clave, int $personas, string $nombre, string $origen) use (&$porClave) {
            $porClave[$clave] ??= self::VACIO;
            $porClave[$clave]['personas'] += $personas;
            $porClave[$clave]['grupos'][] = ['nombre' => $nombre, 'personas' => $personas, 'origen' => $origen];
        };

        Reserva::query()
            ->withoutGlobalScope(SucursalFilterScope::class)
            ->with(['venta' => fn ($query) => $query->withoutGlobalScope(SucursalFilterScope::class)->select('id', 'origen', 'user_id')])
            ->where('sucursal_id', $sucursal->id)
            ->whereIn('producto_id', $productoIds)
            ->where('estado', 'confirmada')
            ->whereBetween('fecha', [$desde, $hasta])
            ->when($ignorarReservas, fn ($query) => $query->whereNotIn('id', $ignorarReservas))
            ->get(['id', 'producto_id', 'fecha', 'cantidad_personas', 'nombre_cliente', 'venta_id'])
            ->each(function ($reserva) use ($sumar) {
                $sumar(
                    $reserva->producto_id . '|' . Carbon::parse($reserva->fecha)->format('Y-m-d H:i:s'),
                    max(1, (int) $reserva->cantidad_personas),
                    $reserva->nombre_cliente ?: 'Sin nombre',
                    self::esEnLinea($reserva->venta) ? 'en línea' : 'mostrador'
                );
            });

        CompraPendiente::query()
            ->vigentes()
            ->where('sucursal_id', $sucursal->id)
            ->when($ignorarPendiente, fn ($query) => $query->where('id', '!=', $ignorarPendiente))
            ->get(['id', 'horarios', 'personas', 'nombre'])
            ->each(function (CompraPendiente $pendiente) use ($sumar) {
                foreach ($pendiente->horarios ?? [] as $tramo) {
                    $sumar(
                        $tramo['producto_id'] . '|' . $tramo['inicio'],
                        max(1, (int) $pendiente->personas),
                        $pendiente->nombre ?: 'Cliente en línea',
                        'pagando en línea'
                    );
                }
            });

        return $porClave;
    }

    /**
     * Toma el candado de la sucursal hasta que termine la transacción en curso.
     *
     * Revisar el cupo y escribir la reserva son dos pasos: sin candado, una venta
     * de mostrador y un apartado de la tienda que llegan al mismo tiempo pasan los
     * dos la revisión y se empalman. Todo lo que revisa cupo y luego aparta o
     * vende lo llama primero, así que se forman en fila por sucursal. Es la misma
     * fila que bloquea Sucursal::tomarFolio(), así que no agrega otro orden de
     * candados.
     */
    public static function bloquear(int $sucursalId): void
    {
        DB::table('sucursales')->where('id', $sucursalId)->lockForUpdate()->first(['id']);
    }

    /**
     * Las ventas en línea anteriores a la columna `origen` se reconocen por el
     * usuario 1, con el que siempre se registraron.
     */
    private static function esEnLinea($venta): bool
    {
        return $venta && ($venta->origen === 'web' || (int) $venta->user_id === 1);
    }

    /**
     * Intervalo configurado para ese día, en minutos.
     */
    public static function intervaloDe(Sucursal $sucursal, CarbonInterface $fecha): int
    {
        $jornada = self::jornadaDe($sucursal, $fecha);

        return $jornada ? $jornada[2] : self::INTERVALO_POR_OMISION;
    }

    /**
     * Todos los horarios en que puede salir un recorrido ese día, estén libres u
     * ocupados. La lista de reservas la usa para pintar la rejilla completa: el
     * operador necesita ver los huecos, no solo lo vendido.
     *
     * @return array<int, string> ['15:30', '16:00', ...]
     */
    public static function rejillaDelDia(Sucursal $sucursal, CarbonInterface $fecha): array
    {
        $jornada = self::jornadaDe($sucursal, $fecha);

        if (! $jornada) {
            return [];
        }

        [$apertura, $cierre, $intervalo] = $jornada;

        $horas = [];

        for ($inicio = $apertura->copy(); $inicio < $cierre; $inicio->addMinutes($intervalo)) {
            $horas[] = $inicio->format('H:i');
        }

        return $horas;
    }

    /**
     * Apertura, cierre e intervalo de la sucursal para ese día, o null si no abre.
     *
     * Los días se guardan sin acento ('sabado', 'miercoles'), así que se comparan
     * normalizados para que un 'Sábado' capturado con acento no deje el día cerrado.
     */
    private static function jornadaDe(Sucursal $sucursal, CarbonInterface $fecha): ?array
    {
        $dias = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
        $hoy = $dias[$fecha->dayOfWeek];

        $jornada = collect($sucursal->horarios ?? [])
            ->first(fn ($h) => self::normalizar($h['dia'] ?? '') === $hoy);

        if (! $jornada || empty($jornada['hora_entrada']) || empty($jornada['hora_salida'])) {
            return null;
        }

        $intervalo = (int) ($jornada['intervalo_minutos'] ?? 0);

        return [
            $fecha->copy()->setTimeFromTimeString($jornada['hora_entrada']),
            $fecha->copy()->setTimeFromTimeString($jornada['hora_salida']),
            $intervalo > 0 ? $intervalo : self::INTERVALO_POR_OMISION,
        ];
    }

    private static function normalizar(string $texto): string
    {
        return strtr(mb_strtolower(trim($texto)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        ]);
    }
}
