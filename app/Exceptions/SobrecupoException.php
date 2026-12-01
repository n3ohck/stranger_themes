<?php

namespace App\Exceptions;

use Carbon\Carbon;
use RuntimeException;

/**
 * El mostrador quiso meter un grupo en un horario donde no cabe, o en un
 * recorrido de un solo grupo que ya tiene gente, sin que el cajero lo confirmara.
 *
 * No es un error de validación: el POS responde mostrando los grupos que ya están
 * y, si el cajero acepta, reenvía la operación con `sobrecupo_aceptado`. Por eso
 * va con 409 y su propia llave, para que la pantalla la distinga de un 422.
 */
class SobrecupoException extends RuntimeException
{
    public array $excesos;

    public function __construct(array $excesos)
    {
        $this->excesos = $excesos;

        parent::__construct(self::mensajeDe($excesos));
    }

    public function render()
    {
        return response()->json([
            'message' => $this->getMessage(),
            'sobrecupo' => collect($this->excesos)->map(function (array $exceso) {
                $inicio = Carbon::parse($exceso['inicio']);

                return $exceso + [
                    'fecha' => $inicio->toDateString(),
                    'hora' => $inicio->format('H:i'),
                ];
            })->values(),
        ], 409);
    }

    private static function mensajeDe(array $excesos): string
    {
        $primero = $excesos[0] ?? null;

        if (! $primero) {
            return 'El horario ya no tiene lugar.';
        }

        $hora = Carbon::parse($primero['inicio'])->format('H:i');

        return $primero['un_grupo'] && $primero['ocupados'] > 0
            ? "{$primero['producto']} de las {$hora} ya tiene otro grupo. Confirma si quieres juntarlos."
            : "{$primero['producto']} de las {$hora} se pasaría del cupo. Confirma si de todos modos caben.";
    }
}
