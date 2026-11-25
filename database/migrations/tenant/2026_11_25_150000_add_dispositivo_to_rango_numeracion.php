<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-18 — rangos de numeración por dispositivo (spec: "sucursal o dispositivo"). El
 * celular del mensajero numera guías sin conexión con su propio rango (MSG-14) y el servidor valida
 * el número al sincronizar. La numeración del servidor no usa estos rangos.
 *
 * El mensajero pasa a tener `guia.crear` (registra la guía en el recojo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rango_numeracion', function (Blueprint $table) {
            $table->foreignId('dispositivo_id')->nullable()->after('sucursal_id')->constrained('dispositivo')->nullOnDelete();
        });

        $mensajero = DB::table('rol')->where('codigo', 'mensajero')->value('id');
        if ($mensajero) {
            DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $mensajero, 'permiso' => 'guia.crear']);
        }
    }

    public function down(): void
    {
        $mensajero = DB::table('rol')->where('codigo', 'mensajero')->value('id');
        DB::table('rol_permiso')->where('rol_id', $mensajero)->where('permiso', 'guia.crear')->delete();
        Schema::table('rango_numeracion', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dispositivo_id');
        });
    }
};
