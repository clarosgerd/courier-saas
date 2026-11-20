<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3 -- `servicio` (sección 6 del .sql): el catálogo que `guia.servicio_id`
 * venía esperando desde la fase 2 (columna sin FK hasta ahora). `tarifa_seguro`
 * (tasas del seguro opcional por categoría) también entra acá porque
 * `guia_seguro`/`guia_seguro_item` (fase 2) estaban esperando que `servicio`
 * existiera para activar sus triggers de validación (ver la migración de
 * `fn_peso_tarifable`/triggers más abajo en esta fase).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicio', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 10)->unique();
            $table->string('nombre', 80);
            $table->enum('ambito', ['LOCAL', 'NACIONAL', 'AEREO']);
            $table->string('tipo_carga', 10)->nullable();
            $table->foreign('tipo_carga')->references('codigo')->on('tipo_carga');
            $table->smallInteger('horas_compromiso')->nullable();
            $table->decimal('factor_volumetrico', 8, 2)->default(5000);
            $table->boolean('admite_seguro')->default(true);
            $table->boolean('exige_foto_recojo')->default(false);
            $table->boolean('exige_doc_entrega')->default(false);
            $table->boolean('permite_cambio_fecha')->default(true);
            $table->boolean('permite_cambio_lugar')->default(true);
            $table->boolean('permite_autorizado')->default(true);
            $table->boolean('cambio_lugar_requiere_aprobacion')->default(false);
            $table->smallInteger('max_dias_reprogramar')->default(5);
            $table->boolean('permite_ventana_entrega')->default(true);
            $table->boolean('visible_cliente')->default(true);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('tarifa_seguro', function (Blueprint $table) {
            $table->id();
            $table->enum('categoria', ['ELECTRONICO', 'FRAGIL', 'GENERAL']);
            $table->decimal('tasa', 6, 4);
            $table->decimal('prima_minima', 12, 2)->default(0);
            $table->decimal('valor_max_asegurable', 12, 2)->nullable();
            $table->string('aseguradora', 120)->nullable();
            $table->boolean('activa')->default(true);

            $table->unique('categoria');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tarifa_seguro');
        Schema::dropIfExists('servicio');
    }
};
