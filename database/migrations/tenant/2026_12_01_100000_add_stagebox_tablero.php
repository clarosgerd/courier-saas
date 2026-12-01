<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** StageBOX · tablero: el permiso `box.tablero` para el operador del casillero. */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('rol')->where('codigo', 'operador_box')->value('id');
        if ($id) {
            DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => 'box.tablero']);
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'box.tablero')->delete();
    }
};
