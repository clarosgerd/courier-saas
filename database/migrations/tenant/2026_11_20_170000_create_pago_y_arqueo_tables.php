<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 7 (Cobros y facturación ampliados) -- `pago`+`arqueo` (sección 13 del
 * .sql). Conceptos nuevos, no estaban cubiertos por `Settlement`/T22
 * (que es "cierre de COD por mensajero", una cosa distinta): `pago` es el
 * registro de cada cobro individual (flete, COD, abono a cuenta corriente);
 * `arqueo` es el cuadre de efectivo físico declarado vs. esperado.
 * `personal_id`/`usuario_id` del .sql -> `user_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->nullable()->constrained('cliente')->nullOnDelete();
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->enum('concepto', ['FLETE', 'COD', 'ABONO_CC']);
            $table->enum('medio', ['EFECTIVO', 'QR', 'TRANSFERENCIA', 'TARJETA']);
            $table->decimal('importe', 12, 2);
            $table->char('moneda', 3)->default('BOB');
            $table->enum('estado', ['PENDIENTE', 'CONFIRMADO', 'RECHAZADO', 'ANULADO'])->default('PENDIENTE');
            $table->string('referencia_externa', 80)->nullable();
            $table->foreignId('cobrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('jornada_id')->nullable()->constrained('jornada')->nullOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->timestampTz('pagado_en')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['medio', 'referencia_externa']);
            $table->index('guia_id');
        });
        DB::statement('ALTER TABLE pago ADD CONSTRAINT pago_importe_check CHECK (importe > 0)');

        Schema::create('arqueo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->foreignId('jornada_id')->nullable()->constrained('jornada')->nullOnDelete();
            $table->foreignId('responsable_id')->constrained('users');
            $table->decimal('importe_esperado', 12, 2);
            $table->decimal('importe_entregado', 12, 2);
            $table->jsonb('denominaciones')->nullable();
            $table->enum('estado', ['DECLARADO', 'CONFIRMADO', 'CON_DIFERENCIA'])->default('DECLARADO');
            $table->timestampTz('declarado_en')->nullable();
            $table->foreignId('confirmado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmado_en')->nullable();
            $table->text('observaciones')->nullable();
            $table->timestampTz('realizado_en')->useCurrent();
            $table->foreignId('realizado_por')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::statement('ALTER TABLE arqueo ADD COLUMN diferencia numeric(12,2) GENERATED ALWAYS AS (importe_entregado - importe_esperado) STORED');
    }

    public function down(): void
    {
        Schema::dropIfExists('arqueo');
        Schema::dropIfExists('pago');
    }
};
