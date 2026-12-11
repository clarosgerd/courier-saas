<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de llamadas a servicios externos (documento guía: "toda integración queda registrada en
 * `integracion_log`"). Hoy la usa ERPbo: cada llamada queda con lo enviado (sin contraseña ni
 * token), lo respondido (sin el XML, que pesa), el código de ERPbo y cuánto tardó. Se ve desde el
 * detalle de la factura en StageADMIN.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integracion_log', function (Blueprint $table) {
            $table->id();
            $table->string('servicio', 30);
            $table->string('operacion', 60);
            $table->foreignId('factura_id')->nullable()->constrained('factura')->nullOnDelete();
            $table->boolean('ok');
            $table->smallInteger('http_status')->nullable();
            $table->string('codigo', 20)->nullable();
            $table->text('descripcion')->nullable();
            $table->jsonb('request')->nullable();
            $table->jsonb('response')->nullable();
            $table->integer('ms')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['servicio', 'created_at']);
            $table->index('factura_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integracion_log');
    }
};
