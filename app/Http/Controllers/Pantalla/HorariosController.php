<?php

namespace App\Http\Controllers\Pantalla;

use App\Http\Controllers\Controller;
use App\Models\Sucursal;
use App\Support\Tienda\HorariosPublicos;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Pantalla pública de horarios del mostrador: una tableta frente a los clientes
 * con lo que queda disponible hoy y los próximos días.
 *
 * Sin sesión ni login. La sucursal sale de la URL (por su slug), nunca de
 * quien esté autenticado. No obedece el modo de la tienda en línea: en mostrador
 * se vende siempre.
 */
class HorariosController extends Controller
{
    /** Segundos que se reutiliza la respuesta de una sucursal y día. */
    public const CACHE_SEGUNDOS = 15;

    public function pagina(Sucursal $sucursal)
    {
        return view('pantalla', [
            'sucursal' => $sucursal,
        ]);
    }

    public function show(Request $request, Sucursal $sucursal)
    {
        $ahora = Carbon::now();
        $hoy = $ahora->copy()->startOfDay();
        $ultimo = $hoy->copy()->addDays(HorariosPublicos::DIAS_ADELANTE - 1);

        $fecha = $hoy;

        if ($request->filled('fecha')) {
            $texto = (string) $request->query('fecha');
            $fecha = preg_match('/^\d{4}-\d{2}-\d{2}$/', $texto)
                ? Carbon::createFromFormat('!Y-m-d', $texto)
                : null;

            // Respuesta JSON siempre: el grupo no lleva `api` y la validación de
            // Laravel redirigiría hacia atrás si la petición no pide JSON.
            if (! $fecha || $fecha->format('Y-m-d') !== $texto || $fecha->lt($hoy) || $fecha->gt($ultimo)) {
                return $this->sinCache(response()->json([
                    'error' => 'Elige un día entre hoy y los próximos ' . HorariosPublicos::DIAS_ADELANTE . ' días.',
                ], 422));
            }
        }

        $dia = Cache::remember(
            'pantalla-horarios:' . $sucursal->id . ':' . $fecha->toDateString(),
            self::CACHE_SEGUNDOS,
            fn () => HorariosPublicos::delDia($sucursal, $fecha)
        );

        return $this->sinCache(response()->json([
            'sucursal' => [
                'nombre' => $sucursal->razon_social,
                'slug' => $sucursal->slug,
            ],
            // El reloj de la tableta puede estar mal: "ahora" y "hoy" mandan.
            'ahora' => $ahora->format('Y-m-d H:i:s'),
            'hoy' => $hoy->toDateString(),
            'fecha' => $fecha->toDateString(),
            'dias' => HorariosPublicos::diasQueAbre($sucursal, $hoy),
            'version' => self::version(),
        ] + $dia));
    }

    /**
     * Huella del JS de la pantalla. Una tableta no se recarga nunca: si cambia
     * (hubo despliegue), la página se recarga sola.
     */
    public static function version(): ?string
    {
        $manifiesto = public_path('mix-manifest.json');

        if (! is_file($manifiesto)) {
            return null;
        }

        $rutas = json_decode((string) file_get_contents($manifiesto), true) ?: [];

        return $rutas['/js/pantalla.js'] ?? null;
    }

    /**
     * El cupo cambia a cada venta: que ningún proxy (LiteSpeed en Hostinger) ni
     * el navegador guarden la respuesta.
     */
    private function sinCache($respuesta)
    {
        $respuesta->headers->set('Cache-Control', 'no-store, max-age=0');

        return $respuesta;
    }
}
