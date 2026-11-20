<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9 -- `reclamo`+`reclamo_documento` (sección 14 del .sql). `numero` es
 * un bigint simple y único (mismo criterio que `despacho.numero`/
 * `manifiesto.numero` de la fase 6: lo asigna quien lo crea, no hay
 * generador automático todavía). `tope_asegurado` viene de `guia_seguro`
 * (fase 3) cuando la guía es Valioso -- el constraint solo verifica que lo
 * aprobado no lo exceda, no lo calcula.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reclamo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('numero')->unique();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->foreignId('cliente_id')->constrained('cliente');
            $table->enum('tipo', ['PERDIDA', 'DANO', 'DEMORA', 'FALTANTE', 'COBRO']);
            $table->text('descripcion');
            $table->decimal('monto_reclamado', 12, 2)->default(0);
            $table->decimal('monto_aprobado', 12, 2)->nullable();
            $table->decimal('tope_asegurado', 12, 2)->nullable();
            $table->enum('estado', ['RECIBIDO', 'EN_REVISION', 'APROBADO', 'RECHAZADO', 'PAGADO'])->default('RECIBIDO');
            $table->date('plazo_respuesta');
            $table->text('resolucion')->nullable();
            $table->foreignId('excepcion_id')->nullable()->constrained('excepcion')->nullOnDelete();
            $table->jsonb('datos_pago')->nullable();
            $table->timestampTz('pagado_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::statement('ALTER TABLE reclamo ADD CONSTRAINT reclamo_monto_vs_tope_check CHECK (monto_aprobado IS NULL OR tope_asegurado IS NULL OR monto_aprobado <= tope_asegurado)');

        Schema::create('reclamo_documento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reclamo_id')->constrained('reclamo')->cascadeOnDelete();
            $table->enum('tipo', ['FOTO', 'FACTURA', 'DOCUMENTO', 'MENSAJE']);
            $table->text('url')->nullable();
            $table->text('texto')->nullable();
            $table->enum('autor_tipo', ['CLIENTE', 'EMPRESA']);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reclamo_documento');
        Schema::dropIfExists('reclamo');
    }
};
