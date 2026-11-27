<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageLOG · LOG-11 Red de hubs y tramos: el costo de cada tramo (itinerario) y el permiso
 * `red.configurar` para el despachador.
 */
return new class extends Migration
{
    private const NUEVOS = ['despachador' => ['red.configurar']];

    public function up(): void
    {
        Schema::table('itinerario', function (Blueprint $table) {
            $table->decimal('costo', 10, 2)->nullable();
        });

        foreach (self::NUEVOS as $rol => $permisos) {
            $id = DB::table('rol')->where('codigo', $rol)->value('id');
            foreach ($id ? $permisos : [] as $p) {
                if (CatalogoPermisos::existe($p)) {
                    DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'red.configurar')->delete();
        Schema::table('itinerario', fn (Blueprint $table) => $table->dropColumn('costo'));
    }
};
