<?php

namespace Tests\Feature;

use App\Models\CompraPendiente;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use App\Scopes\SucursalFilterScope;
use App\Support\Roles;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Pantalla pública de horarios del mostrador (/horarios/{slug}).
 *
 * Lo importante: que una pantalla frente a los clientes nunca enseñe nombres,
 * teléfonos ni ocupación exacta, y que cuente los lugares igual que la tienda y
 * el POS (reservas confirmadas + apartados web vigentes).
 *
 * DatabaseTransactions y datos propios: se puede correr contra una copia de
 * producción, todo se revierte al terminar.
 */
class PantallaHorariosTest extends TestCase
{
    use DatabaseTransactions;

    /** Jueves. */
    private const DIA = '2026-12-10';

    private Sucursal $a;
    private Sucursal $b;
    private Producto $winchester;
    private Producto $manicomio;
    private int $ventaId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viajarA('09:00');

        // A: jueves a domingo cada 30 minutos, como Plaza Vallarta.
        $this->a = Sucursal::forceCreate([
            'razon_social' => 'Prueba Pantalla A',
            'prefijo_folio' => 'PPA',
            'slug' => 'prueba-pantalla-a',
            'horarios' => $this->horarios(['jueves', 'viernes', 'sabado', 'domingo'], '17:00', '20:00', 30),
        ]);

        // B: martes a domingo cada hora, como San Ángel.
        $this->b = Sucursal::forceCreate([
            'razon_social' => 'Prueba Pantalla B',
            'prefijo_folio' => 'PPB',
            'slug' => 'prueba-pantalla-b',
            'horarios' => $this->horarios(['martes', 'miercoles', 'jueves', 'viernes', 'sabado', 'domingo'], '17:00', '20:00', 60),
        ]);

        $this->winchester = $this->producto($this->a, 'Winchester Prueba', 'tour', ['duracion_minutos' => 25]);
        $this->manicomio = $this->producto($this->a, 'Manicomio Prueba', 'tour', ['duracion_minutos' => 25]);

        $this->ventaId = Venta::withoutGlobalScope(SucursalFilterScope::class)->forceCreate([
            'user_id' => 1,
            'sucursal_id' => $this->a->id,
            'folio' => 'PPA-1',
            'total' => 0,
        ])->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_filas_segun_la_cadencia_de_cada_sucursal_y_dias_que_abre(): void
    {
        $this->producto($this->b, 'Cuarentena Prueba', 'tour', ['duracion_minutos' => 50]);

        $a = $this->horariosDe($this->a)->assertOk();
        $this->assertSame(['17:00', '17:30', '18:00', '18:30', '19:00', '19:30'], $this->inicios($a));
        $this->assertSame(30, $a->json('intervalo_minutos'));
        $this->assertTrue($a->json('abre'));
        $this->assertSame('2026-12-10', $a->json('hoy'));
        $this->assertSame('2026-12-10', $a->json('fecha'));
        $this->assertSame('2026-12-10 09:00:00', $a->json('ahora'));
        $this->assertSame(['Winchester Prueba', 'Manicomio Prueba'], collect($a->json('recorridos'))->pluck('nombre')->all());

        // Jueves a domingo dentro de 14 días: dos semanas de cuatro días.
        $this->assertSame([
            '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13',
            '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20',
        ], $a->json('dias'));

        $b = $this->horariosDe($this->b)->assertOk();
        $this->assertSame(['17:00', '18:00', '19:00'], $this->inicios($b));
        $this->assertSame(60, $b->json('intervalo_minutos'));
        $this->assertCount(12, $b->json('dias'));

        // Miércoles: A no abre.
        $cerrado = $this->horariosDe($this->a, '2026-12-16')->assertOk();
        $this->assertFalse($cerrado->json('abre'));
        $this->assertSame([], $cerrado->json('horarios'));
    }

    public function test_nunca_expone_nombres_telefonos_ni_ocupacion(): void
    {
        $this->reservar($this->winchester, '18:00', 3, 'Rocío Confidencial');
        $this->apartar($this->winchester, '18:00', 2, [
            'nombre' => 'Pedro Secreto', 'telefono' => '4421234567', 'email' => 'pedro.secreto@example.test',
        ]);

        $respuesta = $this->horariosDe($this->a)->assertOk();

        foreach (['Rocío', 'Confidencial', 'Pedro Secreto', '4421234567', 'pedro.secreto', 'PPA-1'] as $texto) {
            $respuesta->assertDontSee($texto, false);
        }

        $llaves = $this->llaves($respuesta->json());
        foreach (['grupos', 'tramos', 'ocupados', 'capacidad', 'nombre_cliente', 'telefono', 'email', 'folio', 'precio'] as $prohibida) {
            $this->assertNotContains($prohibida, $llaves, "La respuesta no debe llevar `{$prohibida}`.");
        }

        // Solo los campos de la lista blanca.
        $this->assertSame(['id', 'estado', 'lugares'], array_keys($respuesta->json('horarios.0.recorridos.0')));
    }

    public function test_los_lugares_cuentan_reservas_y_apartados_vigentes_y_solo_al_final_llevan_numero(): void
    {
        // 3 en mostrador + 2 apartados en línea = 5 de 8: quedan 3, "últimos".
        $this->reservar($this->winchester, '18:00', 3);
        $this->apartar($this->winchester, '18:00', 2);
        // No cuentan: reserva cancelada y apartado vencido o liberado.
        $this->reservar($this->winchester, '18:00', 4, 'Cancelado', 'cancelada');
        $this->apartar($this->winchester, '18:00', 4, ['expira_en' => Carbon::now()->subMinute()]);
        $this->apartar($this->winchester, '18:00', 4, ['estado' => 'liberada']);

        // 3 de 8: quedan 5, "disponible" y sin número.
        $this->reservar($this->winchester, '18:30', 3);

        $respuesta = $this->horariosDe($this->a);

        $this->assertSame(['estado' => 'ultimos', 'lugares' => 3], $this->celda($respuesta, '18:00', $this->winchester));
        $this->assertSame(['estado' => 'disponible', 'lugares' => null], $this->celda($respuesta, '18:30', $this->winchester));
        $this->assertSame(['estado' => 'disponible', 'lugares' => null], $this->celda($respuesta, '19:00', $this->winchester));
    }

    public function test_lleno_y_sobrecupo(): void
    {
        $this->reservar($this->winchester, '18:00', 8);
        // Se pasó en mostrador con confirmación: sigue siendo "lleno", no negativo.
        $this->reservar($this->winchester, '18:30', 10);

        $respuesta = $this->horariosDe($this->a);

        $this->assertSame(['estado' => 'lleno', 'lugares' => 0], $this->celda($respuesta, '18:00', $this->winchester));
        $this->assertSame(['estado' => 'lleno', 'lugares' => 0], $this->celda($respuesta, '18:30', $this->winchester));
        // El otro recorrido de la misma hora no se ve afectado.
        $this->assertSame('disponible', $this->celda($respuesta, '18:00', $this->manicomio)['estado']);
    }

    public function test_sala_de_un_grupo_nunca_lleva_numero(): void
    {
        $sala = $this->producto($this->a, 'Sala Prueba', 'tour', ['un_grupo_por_horario' => true, 'duracion_minutos' => 25]);
        $this->reservar($sala, '18:00', 1);
        // Con 6 de 8 un recorrido compartido diría "últimos 2"; la sala no.
        $chica = $this->producto($this->a, 'Sala Chica', 'tour', ['un_grupo_por_horario' => true, 'capacidad' => 2, 'duracion_minutos' => 25]);

        $respuesta = $this->horariosDe($this->a);

        $this->assertSame(['estado' => 'disponible', 'lugares' => null], $this->celda($respuesta, '17:30', $sala));
        $this->assertSame(['estado' => 'lleno', 'lugares' => 0], $this->celda($respuesta, '18:00', $sala));
        $this->assertSame(['estado' => 'disponible', 'lugares' => null], $this->celda($respuesta, '18:00', $chica));
    }

    public function test_un_recorrido_chico_vacio_no_sale_como_ultimos(): void
    {
        $chico = $this->producto($this->a, 'Recorrido Chico', 'tour', ['capacidad' => 2, 'duracion_minutos' => 25]);
        $this->reservar($chico, '18:30', 1);

        $respuesta = $this->horariosDe($this->a);

        $this->assertSame(['estado' => 'disponible', 'lugares' => null], $this->celda($respuesta, '18:00', $chico));
        $this->assertSame(['estado' => 'ultimos', 'lugares' => 1], $this->celda($respuesta, '18:30', $chico));
    }

    public function test_salidas_pasadas_se_ocultan_y_la_siguiente_se_ve_con_anticipacion_cero(): void
    {
        $this->viajarA('17:20');

        $respuesta = $this->horariosDe($this->a);

        // 17:00 ya salió; 17:30 sale en 10 minutos y en mostrador sí se vende.
        $this->assertSame(['17:30', '18:00', '18:30', '19:00', '19:30'], $this->inicios($respuesta));
    }

    public function test_un_recorrido_que_no_termina_antes_del_cierre_no_sale_en_esa_fila(): void
    {
        // 19:30 + 45 min = 20:15, después del cierre de las 20:00.
        $largo = $this->producto($this->a, 'Recorrido Largo', 'tour', ['duracion_minutos' => 45]);

        $respuesta = $this->horariosDe($this->a);

        $this->assertSame(['estado' => 'no_sale', 'lugares' => null], $this->celda($respuesta, '19:30', $largo));
        $this->assertSame('disponible', $this->celda($respuesta, '19:30', $this->winchester)['estado']);
        $this->assertSame('disponible', $this->celda($respuesta, '19:00', $largo)['estado']);
    }

    public function test_solo_recorridos_sueltos_visibles_de_la_sucursal(): void
    {
        $this->producto($this->a, 'Paquete Prueba', 'tour_paquete', [
            'tours' => [['producto_id' => (string) $this->winchester->id], ['producto_id' => (string) $this->manicomio->id]],
        ]);
        $this->producto($this->a, 'Oculto Prueba', 'tour', ['visible_en_tienda' => false]);
        $this->producto($this->a, 'Playera Prueba', 'articulo');
        $this->producto($this->b, 'De Otra Sucursal', 'tour');
        $this->producto($this->a, 'Borrado Prueba', 'tour')->delete();

        $respuesta = $this->horariosDe($this->a);

        $this->assertSame(['Winchester Prueba', 'Manicomio Prueba'], collect($respuesta->json('recorridos'))->pluck('nombre')->all());
        $this->assertCount(2, $respuesta->json('horarios.0.recorridos'));
    }

    public function test_un_administrador_con_sesion_en_otra_sucursal_ve_la_sucursal_de_la_url(): void
    {
        $admin = User::forceCreate([
            'user' => 'admin.pantalla', 'email' => 'admin.pantalla@example.test', 'name' => 'admin.pantalla',
            'password' => Hash::make('prueba-secreta'), 'sucursal_id' => $this->b->id,
        ]);
        $admin->assignRole(Roles::ADMINISTRADOR);

        $this->actingAs($admin);
        $this->reservar($this->winchester, '18:00', 8);

        $respuesta = $this->horariosDe($this->a)->assertOk();

        $this->assertSame('Prueba Pantalla A', $respuesta->json('sucursal.nombre'));
        $this->assertSame(['Winchester Prueba', 'Manicomio Prueba'], collect($respuesta->json('recorridos'))->pluck('nombre')->all());
        $this->assertSame('lleno', $this->celda($respuesta, '18:00', $this->winchester)['estado']);
    }

    public function test_fecha_fuera_de_rango_slug_inexistente_y_limite(): void
    {
        $this->horariosDe($this->a, '2026-12-09')->assertStatus(422);
        $this->horariosDe($this->a, '2026-12-24')->assertStatus(422); // hoy + 14
        $this->horariosDe($this->a, '2026-02-30')->assertStatus(422);
        $this->horariosDe($this->a, 'mañana')->assertStatus(422);
        $this->horariosDe($this->a, '2026-12-23')->assertOk(); // hoy + 13

        $this->getJson('/pantalla-api/horarios/no-existe')->assertNotFound();
        $this->get('/horarios/no-existe')->assertNotFound();

        // Una sucursal borrada tampoco tiene pantalla.
        $this->b->delete();
        $this->horariosDe($this->b)->assertNotFound();

        // 30 por minuto por IP (ya van 7).
        for ($i = 0; $i < 23; $i++) {
            $this->horariosDe($this->a)->assertOk();
        }
        $this->horariosDe($this->a)->assertStatus(429);
    }

    public function test_respuesta_sin_cache_http_con_cabeceras_de_seguridad_y_cache_de_servidor(): void
    {
        $respuesta = $this->horariosDe($this->a)->assertOk();
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        $respuesta->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertArrayHasKey('version', $respuesta->json());

        // Durante 15 segundos se reutiliza el cálculo; después se ve la venta.
        $this->reservar($this->winchester, '18:00', 8);
        $this->assertSame('disponible', $this->celda($this->horariosDe($this->a), '18:00', $this->winchester)['estado']);

        Carbon::setTestNow(Carbon::now()->addSeconds(16));
        $this->assertSame('lleno', $this->celda($this->horariosDe($this->a), '18:00', $this->winchester)['estado']);

        $pagina = $this->get('/horarios/prueba-pantalla-a')->assertOk();
        $pagina->assertSee('/pantalla-api/horarios/prueba-pantalla-a', false);
        $this->assertStringContainsString("frame-ancestors 'none'", $pagina->headers->get('Content-Security-Policy'));
    }

    public function test_la_migracion_llena_slugs_sin_chocar(): void
    {
        $uno = Sucursal::forceCreate(['razon_social' => 'Sucursal Repetida Pantalla', 'prefijo_folio' => 'SRP1', 'horarios' => []]);
        $dos = Sucursal::forceCreate(['razon_social' => 'Sucursal Repetida Pantalla', 'prefijo_folio' => 'SRP2', 'horarios' => []]);
        DB::table('sucursales')->whereIn('id', [$uno->id, $dos->id])->update(['slug' => null]);

        // La columna ya existe, así que up() solo corre el llenado (sin DDL que
        // rompa la transacción de la prueba).
        require_once database_path('migrations/2026_12_01_180000_add_slug_a_sucursales.php');
        (new \AddSlugASucursales())->up();

        $this->assertSame('sucursal-repetida-pantalla', $uno->fresh()->slug);
        $this->assertSame('sucursal-repetida-pantalla-' . $dos->id, $dos->fresh()->slug);
        // Las que ya tenían no cambian.
        $this->assertSame('prueba-pantalla-a', $this->a->fresh()->slug);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ayudas
    // ─────────────────────────────────────────────────────────────────────────

    private function viajarA(string $hora): void
    {
        Carbon::setTestNow(Carbon::parse(self::DIA . ' ' . $hora));
    }

    private function horarios(array $dias, string $entrada, string $salida, int $intervalo): array
    {
        return collect($dias)->map(fn ($dia) => [
            'dia' => $dia, 'hora_entrada' => $entrada, 'hora_salida' => $salida, 'intervalo_minutos' => (string) $intervalo,
        ])->all();
    }

    private function producto(Sucursal $sucursal, string $nombre, string $tipo, array $extra = []): Producto
    {
        return Producto::withoutGlobalScope(SucursalFilterScope::class)->forceCreate($extra + [
            'sucursal_id' => $sucursal->id,
            'codigo' => 'prueba-pantalla-' . Str::slug($nombre),
            'descripcion' => $nombre,
            'tipo' => $tipo,
            'precio' => 100,
            'existencia' => 0,
            'capacidad' => 8,
            'duracion_minutos' => 50,
            'visible_en_tienda' => true,
        ]);
    }

    private function reservar(Producto $producto, string $hora, int $personas, string $nombre = 'Cliente Prueba', string $estado = 'confirmada'): void
    {
        Reserva::withoutGlobalScope(SucursalFilterScope::class)->forceCreate([
            'producto_id' => $producto->id,
            'sucursal_id' => $producto->sucursal_id,
            'venta_id' => $this->ventaId,
            'nombre_cliente' => $nombre,
            'cantidad_personas' => $personas,
            'fecha' => self::DIA . ' ' . $hora . ':00',
            'estado' => $estado,
        ]);
    }

    private function apartar(Producto $producto, string $hora, int $personas, array $extra = []): void
    {
        CompraPendiente::forceCreate($extra + [
            'referencia' => 'prueba-pantalla-' . Str::random(10),
            'sucursal_id' => $producto->sucursal_id,
            'producto_id' => $producto->id,
            'personas' => $personas,
            'horarios' => [['producto_id' => $producto->id, 'inicio' => self::DIA . ' ' . $hora . ':00']],
            'total' => 100 * $personas,
            'estado' => 'apartada',
            'expira_en' => Carbon::now()->addMinutes(5),
        ]);
    }

    private function horariosDe(Sucursal $sucursal, ?string $fecha = null): TestResponse
    {
        return $this->getJson('/pantalla-api/horarios/' . $sucursal->slug . ($fecha ? '?fecha=' . urlencode($fecha) : ''));
    }

    private function inicios(TestResponse $respuesta): array
    {
        return collect($respuesta->json('horarios'))->pluck('inicio')->all();
    }

    private function celda(TestResponse $respuesta, string $hora, Producto $producto): array
    {
        $fila = collect($respuesta->json('horarios'))->firstWhere('inicio', $hora);
        $this->assertNotNull($fila, "No hay fila de las {$hora}.");

        $celda = collect($fila['recorridos'])->firstWhere('id', $producto->id);
        $this->assertNotNull($celda, "No hay celda de {$producto->descripcion} a las {$hora}.");

        return ['estado' => $celda['estado'], 'lugares' => $celda['lugares']];
    }

    /** Todas las llaves del JSON, a cualquier profundidad. */
    private function llaves(array $datos): array
    {
        $llaves = [];

        foreach ($datos as $llave => $valor) {
            if (is_string($llave)) {
                $llaves[] = $llave;
            }
            if (is_array($valor)) {
                $llaves = array_merge($llaves, $this->llaves($valor));
            }
        }

        return array_unique($llaves);
    }
}
