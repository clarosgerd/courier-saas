<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MSG-20/21 Mostrador móvil: el rol de sistema `agente_movil` (sucursal pequeña o agencia que atiende
 * con un celular) con sus permisos predeterminados.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('rol')->where('codigo', 'agente_movil')->exists() && isset(CatalogoPermisos::ROLES_SISTEMA['agente_movil'])) {
            [$nombre, $descripcion] = CatalogoPermisos::ROLES_SISTEMA['agente_movil'];
            DB::table('rol')->insert(['codigo' => 'agente_movil', 'nombre' => $nombre, 'descripcion' => $descripcion, 'es_sistema' => true,
                'created_at' => now(), 'updated_at' => now()]);
        }
        $id = DB::table('rol')->where('codigo', 'agente_movil')->value('id');
        foreach ($id ? (CatalogoPermisos::PREDETERMINADOS['agente_movil'] ?? []) : [] as $p) {
            if (CatalogoPermisos::existe($p)) {
                DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'mostrador.movil')->delete();
        $id = DB::table('rol')->where('codigo', 'agente_movil')->value('id');
        if ($id && ! DB::table('users')->where('role', 'agente_movil')->exists()) {
            DB::table('rol_permiso')->where('rol_id', $id)->delete();
            DB::table('rol')->whereKey($id)->delete();
        }
    }
};
