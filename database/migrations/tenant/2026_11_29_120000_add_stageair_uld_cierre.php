<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageAIR · AIR-05/06: el ULD es un `contenedor` de tipo ULD atado a un vuelo, con su tipo (pallet
 * o contenedor), tara y peso máximo. El vuelo guarda quién lo cerró y cuándo. Permisos de ULD y de
 * cierre al agente aéreo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contenedor', function (Blueprint $table) {
            $table->foreignId('vuelo_id')->nullable()->constrained('vuelo')->nullOnDelete();
            $table->enum('uld_tipo', ['PALLET', 'CONTENEDOR'])->nullable();
            $table->decimal('tara_kg', 8, 2)->nullable();
            $table->decimal('peso_max_kg', 10, 2)->nullable();
        });
        Schema::table('vuelo', function (Blueprint $table) {
            $table->timestampTz('cerrado_en')->nullable();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('despegue_por')->nullable()->constrained('users')->nullOnDelete();
        });

        $id = DB::table('rol')->where('codigo', 'agente_aereo')->value('id');
        foreach ($id ? ['aire.uld', 'aire.cerrar'] : [] as $p) {
            if (CatalogoPermisos::existe($p)) {
                DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->whereIn('permiso', ['aire.uld', 'aire.cerrar'])->delete();
        Schema::table('vuelo', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cerrado_por');
            $table->dropConstrainedForeignId('despegue_por');
            $table->dropColumn('cerrado_en');
        });
        Schema::table('contenedor', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vuelo_id');
            $table->dropColumn(['uld_tipo', 'tara_kg', 'peso_max_kg']);
        });
    }
};
