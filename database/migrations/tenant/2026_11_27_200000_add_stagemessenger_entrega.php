<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageMESSENGER · MSG-10 Cobro en la entrega: el QR también cobra el contra entrega (COD) y guarda
 * quién lo cobró y en qué jornada (entra a su arqueo). Permiso `entrega.registrar` para el mensajero.
 */
return new class extends Migration
{
    private const NUEVOS = ['mensajero' => ['entrega.registrar']];

    public function up(): void
    {
        DB::statement('ALTER TABLE cobro_qr DROP CONSTRAINT IF EXISTS cobro_qr_concepto_check');
        DB::statement("ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_concepto_check CHECK (concepto IN ('GUIA', 'SALDO', 'COD'))");
        Schema::table('cobro_qr', function (Blueprint $table) {
            $table->foreignId('cobrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('jornada_id')->nullable()->constrained('jornada')->nullOnDelete();
        });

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
        DB::table('rol_permiso')->where('permiso', 'entrega.registrar')->delete();
        Schema::table('cobro_qr', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cobrado_por');
            $table->dropConstrainedForeignId('jornada_id');
        });
        DB::statement('ALTER TABLE cobro_qr DROP CONSTRAINT IF EXISTS cobro_qr_concepto_check');
        DB::statement("ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_concepto_check CHECK (concepto IN ('GUIA', 'SALDO'))");
    }
};
