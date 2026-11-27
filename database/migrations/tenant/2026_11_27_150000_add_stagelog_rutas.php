<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageLOG · LOG-04 Rutas de entrega: la ruta borrador (PLANIFICADA sin publicar), bloqueada
 * (no se re-optimiza) y su sucursal; permiso `ruta.planificar` para el despachador.
 */
return new class extends Migration
{
    private const NUEVOS = ['despachador' => ['ruta.planificar']];

    public function up(): void
    {
        Schema::table('ruta', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->timestampTz('publicada_en')->nullable();
            $table->boolean('bloqueada')->default(false);
            $table->index(['sucursal_id', 'fecha']);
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
        DB::table('rol_permiso')->where('permiso', 'ruta.planificar')->delete();
        Schema::table('ruta', function (Blueprint $table) {
            $table->dropIndex(['sucursal_id', 'fecha']);
            $table->dropConstrainedForeignId('sucursal_id');
            $table->dropColumn(['publicada_en', 'bloqueada']);
        });
    }
};
