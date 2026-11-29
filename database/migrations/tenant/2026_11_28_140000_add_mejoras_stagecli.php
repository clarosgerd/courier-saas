<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mejoras de StageCLI:
 * - `servicio.peso_max_pieza_kg`: tope por pieza del servicio ("Más de 70 kg: elige el servicio
 *   Carga"); vacío = sin tope.
 * - `cobro_qr`: un QR para pagar todas las guías de una carga masiva (concepto CARGA).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servicio', function (Blueprint $table) {
            $table->decimal('peso_max_pieza_kg', 8, 2)->nullable();
        });
        DB::statement('ALTER TABLE cobro_qr DROP CONSTRAINT IF EXISTS cobro_qr_concepto_check');
        DB::statement("ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_concepto_check CHECK (concepto IN ('GUIA', 'SALDO', 'COD', 'CARGA'))");
        Schema::table('cobro_qr', function (Blueprint $table) {
            $table->foreignId('carga_masiva_id')->nullable()->constrained('carga_masiva')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cobro_qr', fn (Blueprint $table) => $table->dropConstrainedForeignId('carga_masiva_id'));
        DB::statement('ALTER TABLE cobro_qr DROP CONSTRAINT IF EXISTS cobro_qr_concepto_check');
        DB::statement("ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_concepto_check CHECK (concepto IN ('GUIA', 'SALDO', 'COD'))");
        Schema::table('servicio', fn (Blueprint $table) => $table->dropColumn('peso_max_pieza_kg'));
    }
};
