<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageCLI · CLI-05/09 Pre-guía del cliente.
 *
 * - `guia.medio_pago_previsto`: cómo eligió pagar el cliente al confirmar (QR ahora, al mensajero
 *   en el recojo, por cobrar al destinatario o a crédito). `modalidad_pago` sigue siendo la del
 *   cobro (PREPAGO / COLLECT / COD / CREDITO).
 * - `guia.imprime_mensajero`: "No tengo impresora": el mensajero lleva las etiquetas al recoger.
 * - `guia.nota_recojo`: la nota para el mensajero. `guia.factura_datos`: NIT/CI y razón social
 *   para la factura cuando se cobre.
 * - `cobro_qr`: cada QR de cobro (de una guía o del saldo de la cuenta corriente) con su
 *   vencimiento (10 minutos) y su estado; al pagarse queda atado al `pago` que lo registró.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guia', function (Blueprint $table) {
            $table->string('medio_pago_previsto', 15)->nullable()->after('modalidad_pago');
            $table->boolean('imprime_mensajero')->default(false)->after('label_generated_at');
            $table->text('nota_recojo')->nullable()->after('imprime_mensajero');
            $table->jsonb('factura_datos')->nullable()->after('nota_recojo');
        });
        DB::statement("ALTER TABLE guia ADD CONSTRAINT guia_medio_pago_previsto_check CHECK (medio_pago_previsto IN ('QR', 'MENSAJERO', 'POR_COBRAR', 'CREDITO', 'SUCURSAL'))");

        Schema::create('cobro_qr', function (Blueprint $table) {
            $table->id();
            $table->uuid('codigo')->unique();
            $table->foreignId('cliente_id')->constrained('cliente');
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->enum('concepto', ['GUIA', 'SALDO']);
            $table->decimal('monto', 12, 2);
            $table->enum('estado', ['ESPERANDO', 'PAGADO', 'VENCIDO', 'ANULADO'])->default('ESPERANDO');
            $table->string('proveedor', 30);
            $table->string('referencia_proveedor', 100)->nullable();
            $table->text('qr');
            $table->timestampTz('vence_en');
            $table->timestampTz('pagado_en')->nullable();
            $table->foreignId('pago_id')->nullable()->constrained('pago')->nullOnDelete();
            $table->foreignId('cliente_usuario_id')->nullable()->constrained('cliente_usuario')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['guia_id', 'estado']);
        });
        DB::statement('ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_monto_check CHECK (monto > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('cobro_qr');
        DB::statement('ALTER TABLE guia DROP CONSTRAINT IF EXISTS guia_medio_pago_previsto_check');
        Schema::table('guia', fn (Blueprint $table) => $table->dropColumn(['medio_pago_previsto', 'imprime_mensajero', 'nota_recojo', 'factura_datos']));
    }
};
