<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** StageMESSENGER · MSG-05 Carga del vehículo: permiso `carga.vehiculo` para el rol mensajero. */
return new class extends Migration
{
    private const NUEVOS = ['mensajero' => ['carga.vehiculo']];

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
        DB::table('rol_permiso')->where('permiso', 'carga.vehiculo')->delete();
    }
};
