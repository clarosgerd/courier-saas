<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageAIR · AIR-03/04: quién asignó la AWB al vuelo, cuándo se confirmó y, al desembarcarla, el
 * motivo, quién, cuándo y a qué vuelo pasó. Permisos de vuelos y planificación al agente aéreo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vuelo_reserva', function (Blueprint $table) {
            $table->foreignId('asignada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmada_en')->nullable();
            $table->text('motivo_descarga')->nullable();
            $table->timestampTz('descargada_en')->nullable();
            $table->foreignId('descargada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('movida_a_vuelo_id')->nullable()->constrained('vuelo')->nullOnDelete();
        });

        $id = DB::table('rol')->where('codigo', 'agente_aereo')->value('id');
        foreach ($id ? ['aire.vuelos', 'aire.planificar'] : [] as $p) {
            if (CatalogoPermisos::existe($p)) {
                DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->whereIn('permiso', ['aire.vuelos', 'aire.planificar'])->delete();
        Schema::table('vuelo_reserva', function (Blueprint $table) {
            $table->dropConstrainedForeignId('asignada_por');
            $table->dropConstrainedForeignId('descargada_por');
            $table->dropConstrainedForeignId('movida_a_vuelo_id');
            $table->dropColumn(['confirmada_en', 'motivo_descarga', 'descargada_en']);
        });
    }
};
