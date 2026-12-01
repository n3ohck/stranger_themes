<?php

namespace Tests\Feature;

use App\Actions\Tienda\ApartarCompraAction;
use App\Actions\Tienda\ConfirmarCompraAction;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Sucursal;
use App\Models\User;
use App\Scopes\SucursalFilterScope;
use App\Support\Roles;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Intentos de empalmar grupos entre el punto de venta y la tienda en línea.
 *
 * Nace del incidente del 27 de noviembre de 2026: la tienda llenó Cuarentena
 * de las 19:00 (8 de 8, dos familias de 4) y a las 18:19 el POS metió un festejo
 * de 9 en la misma sala sin que el cajero lo notara. Cada prueba es un camino
 * por el que eso podía pasar y lo que ahora ocurre.
 *
 * Dos tipos de recorrido:
 *  - `sala`: un grupo por horario (sala de escape). Con alguien dentro, la tienda
 *    ya no la vende y el POS pide confirmación.
 *  - `recorrido`: compartido. Los grupos se juntan hasta llenar la capacidad.
 *
 * Igual que DosSucursalesTest: DatabaseTransactions, todo se revierte al terminar.
 * Crea su propia sucursal y productos, así que no depende de los datos de la base
 * y se puede correr contra una copia de producción.
 */
class EmpalmesTest extends TestCase
{
    use DatabaseTransactions;

    private const DIA = '2026-12-10';
    private const CLAVE = 'prueba-empalmes';

    private Sucursal $sucursal;
    private Producto $sala;
    private Producto $recorrido;
    private Producto $paquete;
    private string $token;
    private \App\Support\Tienda\PasarelaStripe $pasarela;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Mail::fake();
        // Ninguna prueba habla con Stripe, ni por accidente: se puede correr contra
        // una copia de producción que tenga llaves reales en el .env.
        $this->pasarela = $this->pasarelaFalsa();
        $this->viajarA('09:00');

        $this->sucursal = Sucursal::forceCreate([
            'razon_social' => 'Prueba Empalmes',
            'prefijo_folio' => 'PE',
            'horarios' => collect(['lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado', 'domingo'])
                ->map(fn ($dia) => ['dia' => $dia, 'hora_entrada' => '10:00', 'hora_salida' => '22:00', 'intervalo_minutos' => '60'])
                ->all(),
        ]);

        $this->sala = $this->producto('Sala de escape', 'tour', ['un_grupo_por_horario' => true]);
        $this->recorrido = $this->producto('Recorrido compartido', 'tour');
        $this->paquete = $this->producto('Paquete recorrido + sala', 'tour_paquete', [
            'tours' => [['producto_id' => (string) $this->recorrido->id], ['producto_id' => (string) $this->sala->id]],
            'duracion_minutos' => 100,
        ]);

        $cajero = User::forceCreate([
            'user' => 'cajero.empalmes', 'email' => 'cajero.empalmes@example.test', 'name' => 'cajero.empalmes',
            'password' => Hash::make('prueba-secreta'), 'sucursal_id' => $this->sucursal->id,
        ]);
        $cajero->assignRole(Roles::APP_USER);

        $this->token = $this->login($cajero);
        $this->pos('POST', 'caja/apertura', ['monto_apertura' => 500])->assertStatus(201);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * El incidente tal cual: la tienda llena el recorrido y el POS quiere meter 9.
     * Ya no entra sin que el cajero vea a las dos familias y confirme.
     */
    public function test_incidente_el_pos_ya_no_mete_un_grupo_en_un_horario_lleno_sin_confirmar(): void
    {
        $this->comprarEnLinea($this->recorrido, 4, '19:00', 'David Nevarez');
        $this->comprarEnLinea($this->recorrido, 4, '19:00', 'Fedra Andujo Dozal');

        // La tienda ya no ofrece las 19:00 a nadie.
        $this->assertNull($this->horarioEnTienda($this->recorrido, '19:00'));

        // El POS lo ve en rojo: 8 de 8 y quiénes son.
        $horario = $this->horarioEnPos($this->recorrido, '19:00');
        $this->assertSame(8, $horario['ocupados']);
        $this->assertSame(['David Nevarez', 'Fedra Andujo Dozal'], collect($horario['grupos'])->pluck('nombre')->all());

        // Vender 9 sin confirmar: 409 con los grupos, y no se escribe nada.
        $rechazo = $this->vender($this->recorrido, 9, '19:00')->assertStatus(409);
        $exceso = $rechazo->json('sobrecupo.0');
        $this->assertSame(8, $exceso['ocupados']);
        $this->assertSame(9, $exceso['personas']);
        $this->assertSame(['en línea', 'en línea'], collect($exceso['grupos'])->pluck('origen')->all());
        $this->assertSame(8, $this->personasEn($this->recorrido, '19:00'));

        // El cajero lo confirma viendo lo mismo que devolvió el servidor: entra.
        $this->vender($this->recorrido, 9, '19:00', [$this->aceptar($exceso)])->assertStatus(201);
        $this->assertSame(17, $this->personasEn($this->recorrido, '19:00'));
    }

    /** Una confirmación solo vale para lo que el cajero vio. */
    public function test_la_confirmacion_no_sirve_si_la_ocupacion_cambio_o_el_grupo_crecio(): void
    {
        $this->comprarEnLinea($this->recorrido, 4, '18:00', 'Primera Familia');

        // El cajero confirma 6 cuando había 4 (serían 10 de 8)...
        $exceso = $this->vender($this->recorrido, 6, '18:00')->assertStatus(409)->json('sobrecupo.0');

        // ...pero antes de cobrar la tienda vende otros 2: ya no es lo que aceptó.
        $this->comprarEnLinea($this->recorrido, 2, '18:00', 'Llego Despues');
        $nuevo = $this->vender($this->recorrido, 6, '18:00', [$this->aceptar($exceso)])->assertStatus(409)->json('sobrecupo.0');
        $this->assertSame(6, $nuevo['ocupados']);

        // Tampoco vale si el grupo creció después de confirmar.
        $this->vender($this->recorrido, 7, '18:00', [$this->aceptar($nuevo)])->assertStatus(409);

        $this->assertSame(6, $this->personasEn($this->recorrido, '18:00'));
    }

    /** Sala de un solo grupo: si la tienda vendió primero, el POS pregunta aunque quepan. */
    public function test_sala_de_un_grupo_vendida_en_linea_pide_confirmacion_en_el_pos(): void
    {
        $this->comprarEnLinea($this->sala, 2, '17:00', 'Pareja En Linea');

        // Para la tienda la sala está ocupada, aunque queden 6 lugares de 8.
        $this->assertNull($this->horarioEnTienda($this->sala, '17:00'));
        $this->assertSame(8, $this->horarioEnTienda($this->sala, '18:00')['lugares']);
        $this->assertNoSeAparta($this->sala, 2, '17:00');

        // En el POS: 2 + 2 caben en 8, pero es de un solo grupo.
        $exceso = $this->vender($this->sala, 2, '17:00')->assertStatus(409)->json('sobrecupo.0');
        $this->assertTrue($exceso['un_grupo']);
        $this->assertSame('Pareja En Linea', $exceso['grupos'][0]['nombre']);
    }

    /** El caso que contó el cliente: vendido en mostrador primero. La tienda no lo vende. */
    public function test_sala_vendida_en_mostrador_desaparece_de_la_tienda(): void
    {
        $this->vender($this->sala, 3, '18:00')->assertStatus(201);

        $this->assertNull($this->horarioEnTienda($this->sala, '18:00'));
        $this->assertNoSeAparta($this->sala, 1, '18:00');

        // Un recorrido compartido sí sigue a la venta, solo con los lugares que quedan.
        $this->vender($this->recorrido, 5, '18:00')->assertStatus(201);
        $this->assertSame(3, $this->horarioEnTienda($this->recorrido, '18:00', 3)['lugares']);
        $this->assertNoSeAparta($this->recorrido, 4, '18:00');
        $this->comprarEnLinea($this->recorrido, 3, '18:00', 'Ultimos Tres');
        $this->assertNull($this->horarioEnTienda($this->recorrido, '18:00'));
    }

    /** Un paquete de la tienda no puede caer en una sala que el mostrador ya ocupó. */
    public function test_paquete_en_linea_respeta_la_sala_ocupada_en_mostrador(): void
    {
        $this->vender($this->sala, 2, '15:00')->assertStatus(201);

        // Paquete a las 14:00: recorrido 14:00 y sala 15:00 (ocupada). No se ofrece ni se aparta.
        $this->assertNull($this->horarioEnTienda($this->paquete, '14:00'));
        $this->assertNoSeAparta($this->paquete, 2, '14:00');

        // A las 15:00 la sala cae a las 16:00, libre: sí.
        $this->assertNotNull($this->horarioEnTienda($this->paquete, '15:00'));
    }

    /** Mientras un cliente está pagando en línea, su lugar cuenta y el POS lo ve. */
    public function test_el_pos_ve_al_cliente_que_esta_pagando_en_linea(): void
    {
        $compra = app(ApartarCompraAction::class)->apartar([
            'sucursal_id' => $this->sucursal->id, 'producto_id' => $this->sala->id, 'personas' => 4,
            'fecha' => self::DIA, 'hora' => '20:00',
        ]);

        $exceso = $this->vender($this->sala, 2, '20:00')->assertStatus(409)->json('sobrecupo.0');
        $this->assertSame('pagando en línea', $exceso['grupos'][0]['origen']);
        $this->assertSame(4, $exceso['ocupados']);

        // El cajero decide no juntarlos: el cliente en línea paga y entra solo.
        $compra = app(ApartarCompraAction::class)->completar($compra, ['nombre' => 'Pagando Ahora', 'email' => 'cliente.web@example.test']);
        $this->assertNotNull(app(ConfirmarCompraAction::class)->ejecutar($compra->fresh(), 'pi_test_empalmes_pagando'));
        $this->assertSame(4, $this->personasEn($this->sala, '20:00'));
    }

    /**
     * Pago tardío: el apartado venció, el mostrador vendió la sala y el cliente
     * en línea paga después. No se le junta: se le reembolsa.
     */
    public function test_pago_tardio_en_sala_ocupada_se_reembolsa(): void
    {
        $pasarela = $this->pasarela;

        $compra = app(ApartarCompraAction::class)->apartar([
            'sucursal_id' => $this->sucursal->id, 'producto_id' => $this->sala->id, 'personas' => 2,
            'fecha' => self::DIA, 'hora' => '21:00',
        ]);

        $this->viajarA('09:06'); // venció el apartado
        $this->vender($this->sala, 3, '21:00')->assertStatus(201);

        $this->viajarA('09:10');
        $this->assertNull(app(ConfirmarCompraAction::class)->ejecutar($compra->fresh(), 'pi_test_empalmes_tarde'));
        $this->assertSame('reembolsada', $compra->fresh()->estado);
        $this->assertCount(1, $pasarela->reembolsos);
        $this->assertSame(3, $this->personasEn($this->sala, '21:00'));
    }

    /** Mover o cambiar de recorrido en la agenda también pregunta; bajar personas no. */
    public function test_mover_una_reserva_a_un_horario_ocupado_pide_confirmacion(): void
    {
        $this->vender($this->sala, 2, '16:00')->assertStatus(201);
        $this->vender($this->sala, 3, '17:00')->assertStatus(201);
        $reserva = $this->reservaEn($this->sala, '17:00');

        $exceso = $this->pos('PUT', "reservas/{$reserva->id}", ['hora' => '16:00'])->assertStatus(409)->json('sobrecupo.0');
        $this->assertSame('17:00', Carbon::parse($reserva->fresh()->fecha)->format('H:i'));

        // Bajar personas o corregir el nombre sin moverla no pregunta.
        $this->pos('PUT', "reservas/{$reserva->id}", ['personas' => 2, 'nombre_cliente' => 'Otro'])->assertOk();

        // Cambiar de recorrido a uno lleno también pregunta.
        $this->comprarEnLinea($this->recorrido, 8, '17:00', 'Grupo Completo');
        $this->pos('PUT', "reservas/{$reserva->id}", ['producto_id' => $this->recorrido->id])->assertStatus(409);

        // Confirmado (el exceso que vio era con 3; ahora son 2, sigue valiendo).
        $this->pos('PUT', "reservas/{$reserva->id}", ['hora' => '16:00', 'sobrecupo_aceptado' => [$this->aceptar($exceso)]])->assertOk();
        $this->assertSame(4, $this->personasEn($this->sala, '16:00'));
    }

    /** Subir personas (se cobra) tampoco puede pasar del cupo a escondidas. */
    public function test_ampliar_una_reserva_por_encima_del_cupo_pide_confirmacion(): void
    {
        $this->vender($this->recorrido, 7, '21:00')->assertStatus(201);
        $reserva = $this->reservaEn($this->recorrido, '21:00');

        $cuerpo = ['personas' => 9, 'pagos' => [['tipo' => 'efectivo', 'monto' => 1000]]];
        $exceso = $this->pos('POST', "reservas/{$reserva->id}/ampliacion", $cuerpo)->assertStatus(409)->json('sobrecupo.0');
        $this->assertSame(0, $exceso['ocupados']); // no choca consigo misma
        $this->assertSame(9, $exceso['personas']);
        $this->assertSame(7, (int) $reserva->fresh()->cantidad_personas);

        $this->pos('POST', "reservas/{$reserva->id}/ampliacion", $cuerpo + ['sobrecupo_aceptado' => [$this->aceptar($exceso)]])
            ->assertStatus(201);
        $this->assertSame(9, (int) $reserva->fresh()->cantidad_personas);
    }

    /** Lo normal no cambia: un grupo que cabe se vende sin preguntar nada. */
    public function test_un_grupo_que_cabe_no_pide_confirmacion(): void
    {
        $this->vender($this->recorrido, 3, '13:00')->assertStatus(201);
        $this->vender($this->recorrido, 5, '13:00')->assertStatus(201);
        $this->vender($this->sala, 8, '13:00')->assertStatus(201);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ayudas
    // ─────────────────────────────────────────────────────────────────────────

    private function producto(string $nombre, string $tipo, array $extra = []): Producto
    {
        return Producto::withoutGlobalScope(SucursalFilterScope::class)->forceCreate($extra + [
            'sucursal_id' => $this->sucursal->id,
            'codigo' => self::CLAVE . '-' . $nombre,
            'descripcion' => $nombre,
            'tipo' => $tipo,
            'precio' => 100,
            'existencia' => 0,
            'capacidad' => 8,
            'duracion_minutos' => 50,
            'visible_en_tienda' => true,
        ]);
    }

    private function viajarA(string $hora): void
    {
        Carbon::setTestNow(Carbon::parse(self::DIA . ' ' . $hora));
    }

    /** Ver DosSucursalesTest::olvidarSesion(). */
    private function olvidarSesion(): void
    {
        $this->app['auth']->forgetGuards();

        foreach (['auth.driver', 'tymon.jwt.provider.auth', 'tymon.jwt.auth', 'tymon.jwt', 'crud'] as $instancia) {
            $this->app->forgetInstance($instancia);
        }

        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
    }

    private function login(User $user): string
    {
        $this->olvidarSesion();

        return $this->postJson('/pos-api/login', ['account' => $user->user, 'password' => 'prueba-secreta'])
            ->assertOk()
            ->json('token');
    }

    private function pos(string $metodo, string $ruta, array $datos = [])
    {
        $this->olvidarSesion();

        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])->json($metodo, '/pos-api/' . $ruta, $datos);
    }

    private function vender(Producto $producto, int $personas, string $hora, array $aceptados = [])
    {
        return $this->pos('POST', 'ventas', [
            'items' => [[
                'producto_id' => $producto->id,
                'cantidad' => $personas,
                'cliente' => 'Mostrador ' . $hora,
                'reservaciones' => [[
                    'producto_id' => $producto->id, 'fecha' => self::DIA, 'hora' => $hora, 'personas' => $personas,
                ]],
            ]],
            'pagos' => [['tipo' => 'efectivo', 'monto' => 100 * $personas]],
            'sobrecupo_aceptado' => $aceptados,
        ]);
    }

    /** Lo que el POS manda cuando el cajero confirma un exceso. */
    private function aceptar(array $exceso): array
    {
        return collect($exceso)->only(['producto_id', 'inicio', 'ocupados', 'personas'])->all();
    }

    private function comprarEnLinea(Producto $producto, int $personas, string $hora, string $nombre): void
    {
        $this->olvidarSesion();

        $compra = app(ApartarCompraAction::class)->ejecutar([
            'sucursal_id' => $this->sucursal->id, 'producto_id' => $producto->id, 'personas' => $personas,
            'fecha' => self::DIA, 'hora' => $hora, 'nombre' => $nombre, 'email' => 'cliente.web@example.test',
        ]);

        $this->assertNotNull(app(ConfirmarCompraAction::class)->ejecutar($compra, 'pi_test_' . md5($nombre . $hora)));
    }

    private function assertNoSeAparta(Producto $producto, int $personas, string $hora): void
    {
        try {
            app(ApartarCompraAction::class)->apartar([
                'sucursal_id' => $this->sucursal->id, 'producto_id' => $producto->id, 'personas' => $personas,
                'fecha' => self::DIA, 'hora' => $hora,
            ]);
        } catch (ValidationException $e) {
            $this->assertTrue(true);

            return;
        }

        $this->fail("La tienda apartó {$producto->descripcion} a las {$hora} y no debía.");
    }

    private function horarioEnTienda(Producto $producto, string $hora, int $personas = 1): ?array
    {
        $this->olvidarSesion();

        return collect($this->getJson('/tienda-api/disponibilidad?' . http_build_query([
            'sucursal_id' => $this->sucursal->id, 'producto_id' => $producto->id, 'fecha' => self::DIA, 'personas' => $personas,
        ]))->assertOk()->json('horarios'))->firstWhere('inicio', $hora);
    }

    private function horarioEnPos(Producto $producto, string $hora): array
    {
        return collect($this->pos('GET', 'disponibilidad?' . http_build_query([
            'producto_id' => $producto->id, 'fecha' => self::DIA,
        ]))->assertOk()->json('horarios'))->firstWhere('inicio', $hora);
    }

    private function personasEn(Producto $producto, string $hora): int
    {
        return (int) Reserva::withoutGlobalScope(SucursalFilterScope::class)
            ->where('producto_id', $producto->id)
            ->where('fecha', self::DIA . " {$hora}:00")
            ->where('estado', 'confirmada')
            ->sum('cantidad_personas');
    }

    private function reservaEn(Producto $producto, string $hora): Reserva
    {
        return Reserva::withoutGlobalScope(SucursalFilterScope::class)
            ->where('producto_id', $producto->id)
            ->where('fecha', self::DIA . " {$hora}:00")
            ->latest('id')
            ->firstOrFail();
    }

    /** Pasarela de Stripe que registra lo que se le pide, sin llamar a Stripe. */
    private function pasarelaFalsa(): \App\Support\Tienda\PasarelaStripe
    {
        $falsa = new class extends \App\Support\Tienda\PasarelaStripe {
            public array $reembolsos = [];

            public function cerrarSesion(string $sesionId): bool
            {
                return true;
            }

            public function urlSesion(string $sesionId): ?string
            {
                return null;
            }

            public function reembolsar(string $paymentIntent, string $referencia): void
            {
                $this->reembolsos[] = [$paymentIntent, $referencia];
            }
        };

        $this->app->instance(\App\Support\Tienda\PasarelaStripe::class, $falsa);

        return $falsa;
    }
}
