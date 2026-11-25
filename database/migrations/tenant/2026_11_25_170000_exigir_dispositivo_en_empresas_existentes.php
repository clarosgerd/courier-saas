<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADM-04: `operacion.exigir_dispositivo` pasa a estar encendido por defecto. Las empresas que ya
 * operaban (tienen usuarios) quedan explícitamente en false, para que sus mensajeros no se queden
 * sin poder operar de un día para el otro: cada una lo enciende cuando registró los celulares.
 * Una empresa nueva corre esta migración antes de tener usuarios, así que toma el default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('users')->exists()) {
            DB::table('parametro')->insertOrIgnore([
                'clave' => 'operacion.exigir_dispositivo', 'valor' => json_encode(false), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Sin vuelta atrás: el valor guardado es el comportamiento que la empresa ya tenía.
    }
};
