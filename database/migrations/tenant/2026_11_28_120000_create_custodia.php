<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageLOG · LOG-14 Devoluciones y custodia (F2): la tabla `custodia` (modelo v5) suma las prórrogas,
 * observaciones y quién la abrió y la cerró. Permiso `devolucion.gestionar` para el despachador y el
 * operador.
 */
return new class extends Migration
{
    private const NUEVOS = ['despachador' => ['devolucion.gestionar'], 'operador' => ['devolucion.gestionar']];

    public function up(): void
    {
        Schema::table('custodia', function (Blueprint $table) {
            $table->smallInteger('prorrogas')->default(0);
            $table->text('observaciones')->nullable();
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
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
        DB::table('rol_permiso')->where('permiso', 'devolucion.gestionar')->delete();
        Schema::table('custodia', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cerrada_por');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['prorrogas', 'observaciones']);
        });
    }
};
