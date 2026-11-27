<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** StageLOG · LOG-09/10 Despachos, manifiestos y recepción: permiso `despacho.gestionar` para el despachador. */
return new class extends Migration
{
    private const NUEVOS = ['despachador' => ['despacho.gestionar']];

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
        DB::table('rol_permiso')->where('permiso', 'despacho.gestionar')->delete();
    }
};
