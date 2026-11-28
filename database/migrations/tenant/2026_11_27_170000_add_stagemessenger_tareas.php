<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageMESSENGER · MSG-03/06/07: el mensajero reordena su ruta a mano con motivo (queda registrado en
 * la ruta) y el permiso `tareas.ejecutar` para el rol mensajero.
 */
return new class extends Migration
{
    private const NUEVOS = ['mensajero' => ['tareas.ejecutar']];

    public function up(): void
    {
        Schema::table('ruta', function (Blueprint $table) {
            $table->text('reordenada_motivo')->nullable();
            $table->timestampTz('reordenada_en')->nullable();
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
        DB::table('rol_permiso')->where('permiso', 'tareas.ejecutar')->delete();
        Schema::table('ruta', fn (Blueprint $table) => $table->dropColumn(['reordenada_motivo', 'reordenada_en']));
    }
};
