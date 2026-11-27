<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageLOG · LOG-03 Recojos y asignación: quién canceló un recojo y por qué (el supervisor cancela
 * con motivo), y el permiso `recojo.asignar` para el operador.
 */
return new class extends Migration
{
    private const NUEVOS = ['operador' => ['recojo.asignar']];

    public function up(): void
    {
        Schema::table('solicitud_recojo', function (Blueprint $table) {
            $table->text('cancelada_motivo')->nullable();
            $table->foreignId('cancelada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelada_en')->nullable();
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
        DB::table('rol_permiso')->where('permiso', 'recojo.asignar')->delete();
        Schema::table('solicitud_recojo', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelada_por');
            $table->dropColumn(['cancelada_motivo', 'cancelada_en']);
        });
    }
};
