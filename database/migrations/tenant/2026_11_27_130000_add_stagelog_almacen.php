<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageLOG · LOG-06 Lecturas de almacén y LOG-08 Consolidación: la sesión de lecturas (lista de la
 * pantalla), en qué sucursal se leyó y el detalle del resultado ("va a SRE por el hub CBB"); el
 * permiso `almacen.operar` para el despachador.
 */
return new class extends Migration
{
    private const NUEVOS = ['despachador' => ['almacen.operar']];

    public function up(): void
    {
        Schema::table('lectura', function (Blueprint $table) {
            $table->uuid('sesion')->nullable();
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('detalle', 200)->nullable();
            $table->index(['sesion', 'leido_en']);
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
        DB::table('rol_permiso')->where('permiso', 'almacen.operar')->delete();
        Schema::table('lectura', function (Blueprint $table) {
            $table->dropIndex(['sesion', 'leido_en']);
            $table->dropConstrainedForeignId('sucursal_id');
            $table->dropColumn(['sesion', 'detalle']);
        });
    }
};
