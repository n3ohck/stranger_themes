<?php

namespace App\Support\Tienda;

use App\Exceptions\SobrecupoException;
use App\Models\Sucursal;
use Carbon\Carbon;

/**
 * El mostrador puede pasarse del cupo o juntar grupos, pero nunca sin saberlo.
 *
 * Antes el POS solo pintaba un "8/8" de 10 px junto a la hora y dejaba vender:
 * así entró un grupo de 9 a Cuarentena de las 19:00 cuando la tienda ya había
 * vendido los 8 lugares a dos familias. Ahora toda operación del POS que mete
 * gente en un horario (vender, mover, cambiar de recorrido, ampliar) pasa por
 * aquí ANTES de escribir:
 *
 *  - Si el grupo cabe, sigue sin preguntar nada.
 *  - Si se pasa del cupo, o el recorrido es de un solo grupo y ya hay alguien,
 *    se rechaza con SobrecupoException (409) y la lista de quién está.
 *  - El POS se la muestra al cajero; si confirma, reenvía con `sobrecupo_aceptado`,
 *    que dice cuánta gente vio en cada horario.
 *
 * La confirmación solo vale para lo que el cajero vio: si entre que confirmó y
 * cobró llegó otra compra en línea (más ocupados) o subió el grupo (más
 * personas), se vuelve a preguntar. Por eso se guarda lo que vio, no un simple sí.
 */
class ConfirmacionCupo
{
    /**
     * @param  array  $tramos  [['producto_id', 'inicio' => 'Y-m-d H:i[:s]', 'personas'], ...]
     * @param  array  $aceptados  [['producto_id', 'inicio', 'ocupados', 'personas'], ...] lo que el cajero confirmó
     * @param  array  $ignorarReservas  Reservaciones que se están moviendo o ampliando
     *
     * @throws SobrecupoException
     */
    public static function exigir(Sucursal $sucursal, array $tramos, array $aceptados = [], array $ignorarReservas = []): void
    {
        Disponibilidad::bloquear($sucursal->id);

        $pendientes = collect(Disponibilidad::excesos($sucursal, $tramos, $ignorarReservas))
            ->reject(fn (array $exceso) => self::fueAceptado($exceso, $aceptados))
            ->values()
            ->all();

        if ($pendientes !== []) {
            throw new SobrecupoException($pendientes);
        }
    }

    /** Reglas de validación de `sobrecupo_aceptado`, iguales en las tres rutas del POS. */
    public static function reglas(): array
    {
        return [
            'sobrecupo_aceptado' => ['nullable', 'array'],
            'sobrecupo_aceptado.*.producto_id' => ['required', 'integer'],
            'sobrecupo_aceptado.*.inicio' => ['required', 'date'],
            'sobrecupo_aceptado.*.ocupados' => ['required', 'integer', 'min:0'],
            'sobrecupo_aceptado.*.personas' => ['required', 'integer', 'min:1'],
        ];
    }

    private static function fueAceptado(array $exceso, array $aceptados): bool
    {
        $minuto = Carbon::parse($exceso['inicio'])->format('Y-m-d H:i');

        return collect($aceptados)->contains(fn ($aceptado) =>
            (int) ($aceptado['producto_id'] ?? 0) === (int) $exceso['producto_id']
            && Carbon::parse($aceptado['inicio'] ?? '1970-01-01')->format('Y-m-d H:i') === $minuto
            && (int) ($aceptado['ocupados'] ?? -1) >= $exceso['ocupados']
            && (int) ($aceptado['personas'] ?? 0) >= $exceso['personas']
        );
    }
}
