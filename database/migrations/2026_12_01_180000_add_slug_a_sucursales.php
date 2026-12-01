<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AddSlugASucursales extends Migration
{
    /**
     * Nombre de la sucursal en la URL de la pantalla de horarios
     * (/horarios/plaza-vallarta).
     *
     * Nullable: una sucursal sin slug no tiene pantalla (404) hasta que se le
     * capture uno en el panel. Se llena desde la razón social y, si dos chocan,
     * la segunda lleva el id de sufijo. Nunca aborta el despliegue por los datos:
     * si aun así no encuentra un nombre libre, la deja en null.
     */
    public function up()
    {
        if (! Schema::hasColumn('sucursales', 'slug')) {
            Schema::table('sucursales', function (Blueprint $table) {
                $table->string('slug', 120)->nullable()->unique()->after('prefijo_folio');
            });
        }

        $usados = DB::table('sucursales')->whereNotNull('slug')->pluck('slug')->all();

        // Con borradas: el índice único también las cuenta.
        DB::table('sucursales')
            ->whereNull('slug')
            ->orderBy('id')
            ->get(['id', 'razon_social'])
            ->each(function ($sucursal) use (&$usados) {
                $base = Str::limit(Str::slug((string) $sucursal->razon_social), 100, '') ?: 'sucursal';
                $base = trim($base, '-');

                $slug = collect([$base, $base . '-' . $sucursal->id])
                    ->first(fn ($candidato) => ! in_array($candidato, $usados, true));

                if (! $slug) {
                    return;
                }

                DB::table('sucursales')->where('id', $sucursal->id)->update(['slug' => $slug]);
                $usados[] = $slug;
            });
    }

    public function down()
    {
        if (Schema::hasColumn('sucursales', 'slug')) {
            Schema::table('sucursales', function (Blueprint $table) {
                $table->dropUnique(['slug']);
                $table->dropColumn('slug');
            });
        }
    }
}
