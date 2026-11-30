<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageAIR · AIR-07: cierre de la recepción de un vuelo arribado (lo no leído queda faltante) y
 * permisos de llegadas y entregas en aeropuerto al agente aéreo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vuelo', function (Blueprint $table) {
            $table->timestampTz('recepcion_cerrada_en')->nullable();
            $table->foreignId('recepcion_cerrada_por')->nullable()->constrained('users')->nullOnDelete();
        });

        $id = DB::table('rol')->where('codigo', 'agente_aereo')->value('id');
        foreach ($id ? ['aire.llegadas', 'aire.entregar'] : [] as $p) {
            if (CatalogoPermisos::existe($p)) {
                DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->whereIn('permiso', ['aire.llegadas', 'aire.entregar'])->delete();
        Schema::table('vuelo', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recepcion_cerrada_por');
            $table->dropColumn('recepcion_cerrada_en');
        });
    }
};
