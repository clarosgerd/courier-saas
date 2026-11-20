<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9 -- `ajuste_guia` (re-peso/ajuste de cobro, sección 14 del .sql) y
 * `custodia` (envíos no reclamados o retiro en sucursal, sección 14).
 * `ux_custodia_vigente` fuerza una sola custodia VIGENTE por guía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ajuste_guia', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->foreignUuid('pieza_id')->nullable()->constrained('pieza')->nullOnDelete();
            $table->enum('tipo', ['PESO', 'MEDIDAS', 'SERVICIO', 'RECARGO', 'OTRO']);
            $table->jsonb('valor_anterior'); // {"peso_kg":2.3,"largo_cm":40,...}
            $table->jsonb('valor_nuevo');
            $table->decimal('diferencia_importe', 12, 2); // positivo = cobrar mas
            $table->text('foto_url')->nullable();
            $table->foreignId('factura_id')->nullable()->constrained('factura')->nullOnDelete();
            $table->enum('estado', ['REGISTRADO', 'FACTURADO', 'ANULADO'])->default('REGISTRADO');
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('registrado_en')->useCurrent();
        });

        Schema::create('custodia', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->enum('motivo', ['NO_RECLAMADO', 'RETIRO_SUCURSAL', 'RETENIDO', 'RECHAZADO']);
            $table->timestampTz('inicio')->useCurrent();
            $table->smallInteger('dias_gratis')->default(5);
            $table->decimal('tarifa_dia', 12, 2)->default(0);
            $table->date('vence_en');
            $table->enum('accion_al_vencer', ['DEVOLVER', 'DESTRUIR', 'REMATAR'])->default('DEVOLVER');
            $table->enum('estado', ['VIGENTE', 'RETIRADA', 'DEVUELTA', 'DESTRUIDA', 'REMATADA'])->default('VIGENTE');
            $table->timestampTz('cerrada_en')->nullable();
            $table->decimal('cargo_cobrado', 12, 2)->nullable();
        });
        DB::statement("CREATE UNIQUE INDEX ux_custodia_vigente ON custodia (guia_id) WHERE estado = 'VIGENTE'");
    }

    public function down(): void
    {
        Schema::dropIfExists('custodia');
        Schema::dropIfExists('ajuste_guia');
    }
};
