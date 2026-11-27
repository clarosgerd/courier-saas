<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * StageLOG · LOG-13 Solicitudes de cambio del destinatario: permiso `cambio_destinatario.gestionar`
 * para el operador. (`guia.anular`, LOG-12, no lo trae ningún rol de sistema: solo el admin o un rol
 * que lo reciba.)
 */
return new class extends Migration
{
    private const NUEVOS = ['operador' => ['cambio_destinatario.gestionar']];

    public function up(): void
    {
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
        DB::table('rol_permiso')->where('permiso', 'cambio_destinatario.gestionar')->delete();
    }
};
