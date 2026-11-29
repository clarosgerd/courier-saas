<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageAIR · AIR-01/02: las instrucciones de manejo de la AWB (Frágil, Este lado arriba, Refrigerar),
 * las fotos de la inspección de seguridad y el rol de sistema "Agente de carga aérea".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guia', fn (Blueprint $table) => $table->jsonb('instrucciones_manejo')->nullable());
        Schema::table('inspeccion_seguridad', fn (Blueprint $table) => $table->jsonb('fotos')->nullable());

        // El rol puede existir si la empresa se creó con el catálogo nuevo.
        $id = DB::table('rol')->where('codigo', 'agente_aereo')->value('id');
        if (! $id && isset(CatalogoPermisos::ROLES_SISTEMA['agente_aereo'])) {
            [$nombre, $descripcion] = CatalogoPermisos::ROLES_SISTEMA['agente_aereo'];
            $id = DB::table('rol')->insertGetId(['codigo' => 'agente_aereo', 'nombre' => $nombre, 'descripcion' => $descripcion, 'es_sistema' => true,
                'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($id ? (CatalogoPermisos::PREDETERMINADOS['agente_aereo'] ?? []) : [] as $p) {
            if (CatalogoPermisos::existe($p)) {
                DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->whereIn('permiso', ['aire.aceptar', 'aire.inspeccionar'])->delete();
        Schema::table('inspeccion_seguridad', fn (Blueprint $table) => $table->dropColumn('fotos'));
        Schema::table('guia', fn (Blueprint $table) => $table->dropColumn('instrucciones_manejo'));
    }
};
