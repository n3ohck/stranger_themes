<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TotalDelCorteConVentasEnLinea extends Migration
{
    /**
     * El total vendido del corte vuelve a incluir las ventas en línea.
     *
     * Los cortes de la app anterior ya guardaban en `total` lo de mostrador más lo
     * de en línea. El POS nuevo (agosto de 2026) empezó a guardar solo lo de
     * mostrador, y el ticket decía "Total vendido $9,900" con $1,125 en línea en
     * las formas de pago, que sumaban $11,025.
     *
     * `online_cancelado`: ventas en línea que ya entraron a un corte anterior y se
     * cancelaron en este turno. Se restan en el corte en que se cancelan; el corte
     * cerrado no se reescribe.
     *
     * La corrección de los cortes del POS nuevo es idempotente: después de sumar,
     * la fila ya no cumple `total = efectivo + tarjeta + transferencia`, y un corte
     * cerrado con el código nuevo tampoco. No depende del estado de los datos ni
     * puede abortar el despliegue.
     */
    public function up()
    {
        if (! Schema::hasColumn('cortes', 'online_cancelado')) {
            Schema::table('cortes', function (Blueprint $table) {
                $table->decimal('online_cancelado', 10, 2)->default(0)->after('total_online');
            });
        }

        DB::table('cortes')
            ->whereNull('deleted_at')
            ->where('total_online', '>', 0)
            ->where('online_cancelado', 0)
            ->where('fecha_final', '>=', '2026-08-17')
            ->whereRaw('ABS(total - (efectivo + tarjeta + COALESCE(transferencia, 0))) < 0.01')
            ->update(['total' => DB::raw('total + total_online')]);
    }

    /**
     * Deja los cortes del POS nuevo como estaban: total solo de mostrador.
     */
    public function down()
    {
        DB::table('cortes')
            ->whereNull('deleted_at')
            ->where('total_online', '>', 0)
            ->where('fecha_final', '>=', '2026-08-17')
            ->whereRaw('ABS(total - (efectivo + tarjeta + COALESCE(transferencia, 0) + total_online - online_cancelado)) < 0.01')
            ->update(['total' => DB::raw('total - total_online + online_cancelado')]);

        if (Schema::hasColumn('cortes', 'online_cancelado')) {
            Schema::table('cortes', function (Blueprint $table) {
                $table->dropColumn('online_cancelado');
            });
        }
    }
}
