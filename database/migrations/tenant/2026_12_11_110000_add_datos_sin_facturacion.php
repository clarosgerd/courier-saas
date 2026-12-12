<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datos que pide el SIN para emitir con ERPbo (bloque 2 de la facturación real):
 *
 * - `factura`: identificador de la transacción que se manda a ERPbo (con el mismo id, ERPbo devuelve
 *   la misma factura: reintentar no duplica), tipo de documento del comprador, complemento, correo,
 *   medio de pago, documento sector (1 compra-venta, 24 nota de crédito-débito), código de excepción
 *   (1 = NIT inválido aceptado igual), CAFC y motivo de anulación del SIN.
 * - `factura_detalle`: las líneas (concepto, guía, importe). Los códigos SIN se guardan al emitir
 *   (lo que efectivamente se mandó); hasta entonces salen de la configuración de la empresa.
 * - `facturacion_concepto`: actividad económica y producto SIN por concepto (flete, almacenaje...),
 *   con override por servicio. Lo que falta, sale de los parámetros `facturacion.*` de la empresa.
 * - `branches`: código de sucursal y punto de venta en el SIN.
 * - `tipo_documento`: su código en el SIN (catálogo de ERPbo: CI 1, CEX 2, PAS 3, OD 4, NIT 5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factura', function (Blueprint $table) {
            $table->uuid('id_transaccion')->default(DB::raw('gen_random_uuid()'))->unique();
            $table->string('tipo_documento', 5)->nullable();
            $table->string('complemento', 5)->nullable();
            $table->string('correo', 150)->nullable();
            $table->string('medio_pago', 20)->nullable();
            $table->smallInteger('documento_sector')->default(1);
            $table->smallInteger('codigo_excepcion')->default(0);
            $table->string('cafc', 50)->nullable();
            $table->smallInteger('codigo_motivo_anulacion')->nullable();
        });
        DB::statement("UPDATE factura SET documento_sector = 24 WHERE tipo IN ('NOTA_CREDITO', 'NOTA_DEBITO')");

        Schema::create('factura_detalle', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factura_id')->constrained('factura')->cascadeOnDelete();
            $table->smallInteger('nro');
            $table->string('concepto', 20);
            $table->uuid('guia_id')->nullable();
            $table->foreign('guia_id')->references('id')->on('guia')->nullOnDelete();
            $table->foreignId('servicio_id')->nullable()->constrained('servicio')->nullOnDelete();
            $table->string('referencia', 60)->nullable();
            $table->string('descripcion', 500)->nullable();
            $table->decimal('cantidad', 12, 2)->default(1);
            $table->decimal('precio_unitario', 12, 2);
            $table->decimal('descuento', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2);
            $table->string('actividad', 10)->nullable();
            $table->integer('codigo_producto_sin')->nullable();
            $table->string('codigo_producto', 50)->nullable();
            $table->smallInteger('unidad_medida')->nullable();
            $table->unique(['factura_id', 'nro']);
        });

        Schema::create('facturacion_concepto', function (Blueprint $table) {
            $table->id();
            $table->string('concepto', 20);
            $table->foreignId('servicio_id')->nullable()->constrained('servicio')->cascadeOnDelete();
            $table->string('actividad', 10)->nullable();
            $table->integer('codigo_producto_sin')->nullable();
            $table->string('codigo_producto', 50)->nullable();
            $table->smallInteger('unidad_medida')->nullable();
            $table->string('descripcion', 200)->nullable();
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX facturacion_concepto_unico ON facturacion_concepto (concepto, coalesce(servicio_id, 0))');

        Schema::table('branches', function (Blueprint $table) {
            $table->smallInteger('sin_codigo_sucursal')->nullable();
            $table->smallInteger('sin_punto_venta')->nullable();
        });

        Schema::table('tipo_documento', function (Blueprint $table) {
            $table->smallInteger('codigo_sin')->nullable();
        });
        foreach (['CI' => 1, 'CEX' => 2, 'PAS' => 3, 'NIT' => 5] as $codigo => $sin) {
            DB::table('tipo_documento')->where('codigo', $codigo)->update(['codigo_sin' => $sin]);
        }
        DB::table('tipo_documento')->insertOrIgnore(['codigo' => 'OD', 'descripcion' => 'Otro documento de identidad', 'codigo_sin' => 4]);
    }

    public function down(): void
    {
        DB::table('tipo_documento')->where('codigo', 'OD')->delete();
        Schema::table('tipo_documento', fn (Blueprint $t) => $t->dropColumn('codigo_sin'));
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn(['sin_codigo_sucursal', 'sin_punto_venta']));
        Schema::dropIfExists('facturacion_concepto');
        Schema::dropIfExists('factura_detalle');
        Schema::table('factura', fn (Blueprint $t) => $t->dropColumn([
            'id_transaccion', 'tipo_documento', 'complemento', 'correo', 'medio_pago', 'documento_sector', 'codigo_excepcion', 'cafc', 'codigo_motivo_anulacion',
        ]));
    }
};
