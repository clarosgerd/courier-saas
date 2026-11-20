<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 7 -- `factura`+`factura_guia`+`cuenta_corriente_mov` (sección 13 del
 * .sql). No reemplaza a `invoices`/`Invoice` (T05/T25, esquema inerte, nada
 * escribe ahí todavía) -- es un concepto más completo (agrupadas, notas de
 * débito/crédito, respuesta cruda de ERPbo) que queda disponible en paralelo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('factura', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->nullable()->constrained('cliente')->nullOnDelete();
            $table->string('nit_ci', 20);
            $table->string('razon_social', 200);
            $table->enum('tipo', ['INDIVIDUAL', 'AGRUPADA', 'NOTA_DEBITO', 'NOTA_CREDITO']);
            $table->foreignId('factura_origen_id')->nullable()->constrained('factura')->nullOnDelete();
            $table->date('periodo')->nullable();
            $table->decimal('importe_total', 12, 2);
            $table->enum('estado', ['PENDIENTE', 'ENVIADA', 'EMITIDA', 'RECHAZADA', 'ANULADA'])->default('PENDIENTE');
            $table->string('erp_numero', 30)->nullable();
            $table->string('erp_cuf', 80)->nullable();
            $table->text('erp_url_pdf')->nullable();
            $table->jsonb('erp_respuesta')->nullable();
            $table->timestampTz('emitida_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('factura_guia', function (Blueprint $table) {
            $table->foreignId('factura_id')->constrained('factura')->cascadeOnDelete();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->decimal('importe', 12, 2);

            $table->primary(['factura_id', 'guia_id']);
        });

        Schema::create('cuenta_corriente_mov', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('cliente');
            $table->enum('tipo', ['CARGO', 'ABONO', 'AJUSTE']);
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->foreignId('pago_id')->nullable()->constrained('pago')->nullOnDelete();
            $table->foreignId('factura_id')->nullable()->constrained('factura')->nullOnDelete();
            $table->decimal('importe', 12, 2); // positivo = deuda, negativo = abono
            $table->date('vence_en')->nullable();
            $table->string('descripcion', 200)->nullable();
            $table->timestampTz('fecha')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index(['cliente_id', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cuenta_corriente_mov');
        Schema::dropIfExists('factura_guia');
        Schema::dropIfExists('factura');
    }
};
