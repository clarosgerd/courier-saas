<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contingencia CAFC: cuando no hay forma de facturar en línea (sin internet o con el SIN caído), la
 * sucursal entrega una factura manual de un talonario autorizado por el SIN (Código de Autorización
 * de Facturas de Contingencia) y después la regulariza en ERPbo (`api_facturar_cafc`).
 *
 * - `cafc`: los talonarios que el SIN autorizó a la empresa (código y rango de numeración),
 *   opcionalmente de una sucursal.
 * - `factura.numero_cafc` / `fecha_cafc`: el número y el momento de la factura manual; el código
 *   del talonario va en `factura.cafc` (ya existía). Un número no se repite en un talonario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cafc', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 50)->unique();
            $table->string('descripcion', 150)->nullable();
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedInteger('numero_desde');
            $table->unsignedInteger('numero_hasta');
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::table('factura', function (Blueprint $table) {
            $table->unsignedInteger('numero_cafc')->nullable();
            $table->timestampTz('fecha_cafc')->nullable();
            $table->unique(['cafc', 'numero_cafc']);
        });
    }

    public function down(): void
    {
        Schema::table('factura', function (Blueprint $table) {
            $table->dropUnique(['cafc', 'numero_cafc']);
            $table->dropColumn(['numero_cafc', 'fecha_cafc']);
        });
        Schema::dropIfExists('cafc');
    }
};
