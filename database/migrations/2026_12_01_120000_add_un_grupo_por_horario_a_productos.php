<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddUnGrupoPorHorarioAProductos extends Migration
{
    /**
     * Recorridos en los que un horario es de un solo grupo (las salas de escape:
     * no se mete a dos familias que no se conocen en el mismo cuarto). Con la
     * casilla marcada, la tienda en línea no vende una salida que ya tenga gente
     * y el POS pide confirmación antes de juntar a otro grupo.
     *
     * Por omisión false: los recorridos se siguen compartiendo entre grupos hasta
     * que alguien marque la casilla en el panel.
     */
    public function up()
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->boolean('un_grupo_por_horario')->default(false)->after('capacidad');
        });
    }

    public function down()
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->dropColumn('un_grupo_por_horario');
        });
    }
}
