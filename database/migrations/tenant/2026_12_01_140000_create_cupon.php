<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-24 Cupones como forma de pago (modelo v14, sección 14c).
 *
 * - SALDO: un monto en Bs que se consume en uno o varios envíos.
 * - ENVIO: cubre N envíos completos (opcionalmente de un servicio y hasta X kg).
 * - DESCUENTO: rebaja un monto fijo o un porcentaje de un envío (promociones).
 *
 * Modo de facturación: VENTA (se facturó al venderlo; los envíos que paga no generan otra factura),
 * USO (se factura cada envío al usarlo) o DESCUENTO (rebaja lo que se factura del envío). El pago
 * con cupón es un `pago` medio CUPON; `pago.facturable` dice si ese importe se factura.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cupon', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->string('lote', 30)->nullable()->index();
            $table->string('tipo', 10);
            $table->decimal('valor', 12, 2)->nullable();
            $table->decimal('porcentaje', 5, 2)->nullable();
            $table->smallInteger('envios_incluidos')->nullable();
            $table->foreignId('servicio_id')->nullable()->constrained('servicio')->nullOnDelete();
            $table->decimal('peso_max_kg', 10, 2)->nullable();
            $table->decimal('monto_minimo', 12, 2)->default(0);
            $table->foreignId('cliente_id')->nullable()->constrained('cliente')->nullOnDelete();
            $table->string('nit', 20)->nullable();
            $table->smallInteger('usos_max_por_cliente')->nullable();
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable();
            $table->string('estado', 10)->default('ACTIVO');
            $table->string('modo_facturacion', 10);
            $table->decimal('precio_venta', 12, 2)->nullable();
            $table->foreignId('factura_id')->nullable()->constrained('factura')->nullOnDelete();
            $table->string('descripcion', 200)->nullable();
            $table->text('motivo_anulacion')->nullable();
            $table->timestampTz('anulado_en')->nullable();
            $table->foreignId('emitido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE cupon
              ADD CONSTRAINT cupon_codigo_check CHECK (codigo ~ '^[A-Z0-9-]{4,20}$'),
              ADD CONSTRAINT cupon_tipo_check CHECK (tipo IN ('SALDO', 'ENVIO', 'DESCUENTO')),
              ADD CONSTRAINT cupon_estado_check CHECK (estado IN ('ACTIVO', 'AGOTADO', 'VENCIDO', 'ANULADO')),
              ADD CONSTRAINT cupon_modo_check CHECK (modo_facturacion IN ('VENTA', 'USO', 'DESCUENTO')),
              ADD CONSTRAINT cupon_valor_check CHECK (valor IS NULL OR valor > 0),
              ADD CONSTRAINT cupon_porcentaje_check CHECK (porcentaje IS NULL OR (porcentaje > 0 AND porcentaje <= 100)),
              ADD CONSTRAINT cupon_envios_check CHECK (envios_incluidos IS NULL OR envios_incluidos > 0),
              ADD CONSTRAINT cupon_saldo_check CHECK (tipo <> 'SALDO' OR valor IS NOT NULL),
              ADD CONSTRAINT cupon_envio_check CHECK (tipo <> 'ENVIO' OR envios_incluidos IS NOT NULL),
              ADD CONSTRAINT cupon_descuento_check CHECK (tipo <> 'DESCUENTO' OR num_nonnulls(valor, porcentaje) = 1),
              ADD CONSTRAINT cupon_vigencia_check CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)
            SQL);

        Schema::table('pago', function (Blueprint $table) {
            $table->foreignId('cupon_id')->nullable()->constrained('cupon')->nullOnDelete();
            // false: ya facturado al vender el cupón, o es un descuento.
            $table->boolean('facturable')->default(true);
        });
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_medio_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_medio_check CHECK (medio IN ('EFECTIVO', 'QR', 'TRANSFERENCIA', 'TARJETA', 'CUPON'))");

        Schema::create('cupon_uso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cupon_id')->constrained('cupon');
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->foreignId('cliente_id')->nullable()->constrained('cliente')->nullOnDelete();
            $table->decimal('monto_aplicado', 12, 2);
            $table->smallInteger('envios_usados')->default(0);
            $table->foreignId('pago_id')->nullable()->constrained('pago')->nullOnDelete();
            $table->foreignId('usado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('usado_en')->useCurrent();
            $table->timestampTz('anulado_en')->nullable();
            $table->text('motivo_anulacion')->nullable();
            $table->index('cupon_id');
        });
        DB::statement('ALTER TABLE cupon_uso ADD CONSTRAINT cupon_uso_monto_check CHECK (monto_aplicado > 0)');
        // Un cupón por guía (los usos anulados no cuentan).
        DB::statement('CREATE UNIQUE INDEX cupon_uso_guia_unique ON cupon_uso (guia_id) WHERE anulado_en IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('cupon_uso');
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_medio_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_medio_check CHECK (medio IN ('EFECTIVO', 'QR', 'TRANSFERENCIA', 'TARJETA'))");
        Schema::table('pago', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cupon_id');
            $table->dropColumn('facturable');
        });
        Schema::dropIfExists('cupon');
    }
};
