<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3 -- `tarifario`+`tarifa_rango`+`tarifa_distancia`+`recargo`+
 * `recargo_vigencia` (sección 7 del .sql): el motor de tarifas real, que
 * reemplaza al `rates`/`RateResolver` de 4 estrategias (T17, congelado desde
 * esta fase igual que `shipments` -- ver `TarifaResolver` nuevo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tarifario', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80);
            $table->foreignId('servicio_id')->constrained('servicio');
            $table->foreignId('tipo_cliente_id')->nullable()->constrained('tipo_cliente')->nullOnDelete();
            $table->enum('metodo', ['MATRIZ', 'DISTANCIA']);
            $table->char('moneda', 3)->default('BOB');
            $table->date('vigente_desde')->default(now());
            $table->date('vigente_hasta')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('tarifa_rango', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tarifario_id')->constrained('tarifario')->cascadeOnDelete();
            $table->foreignId('ciudad_origen_id')->constrained('ciudad');
            $table->foreignId('ciudad_destino_id')->constrained('ciudad');
            $table->decimal('peso_desde', 10, 2)->default(0);
            $table->decimal('peso_hasta', 10, 2)->nullable();
            $table->decimal('importe_base', 12, 2);
            $table->decimal('importe_kg_adicional', 12, 2)->default(0);

            $table->index(['tarifario_id', 'ciudad_origen_id', 'ciudad_destino_id', 'peso_desde'], 'tarifa_rango_busqueda_idx');
        });
        DB::statement('ALTER TABLE tarifa_rango ADD CONSTRAINT tarifa_rango_peso_check CHECK (peso_hasta IS NULL OR peso_hasta > peso_desde)');

        Schema::create('tarifa_distancia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tarifario_id')->constrained('tarifario')->cascadeOnDelete();
            $table->decimal('km_desde', 8, 2)->default(0);
            $table->decimal('km_hasta', 8, 2)->nullable();
            $table->decimal('importe_base', 12, 2);
            $table->decimal('importe_km', 12, 2)->default(0);
            $table->decimal('importe_kg', 12, 2)->default(0);
            $table->decimal('peso_minimo', 10, 2)->default(1);
        });

        Schema::create('recargo', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 12)->unique();
            $table->string('nombre', 80);
            $table->enum('tipo', ['PORCENTAJE', 'MONTO']);
            $table->decimal('valor', 12, 4);
            $table->decimal('minimo', 12, 2)->default(0);
            $table->jsonb('condicion')->nullable();
            $table->boolean('usa_vigencias')->default(false);
            $table->boolean('activo')->default(true);
        });

        Schema::create('recargo_vigencia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recargo_id')->constrained('recargo')->cascadeOnDelete();
            $table->decimal('valor', 12, 4);
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::statement('ALTER TABLE recargo_vigencia ADD CONSTRAINT recargo_vigencia_fechas_check CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)');
        // 2 vigencias del mismo recargo no pueden superponerse en el tiempo.
        DB::statement(<<<'SQL'
            ALTER TABLE recargo_vigencia ADD CONSTRAINT recargo_vigencia_sin_superposicion
            EXCLUDE USING gist (recargo_id WITH =, daterange(vigente_desde, coalesce(vigente_hasta, 'infinity'::date), '[]') WITH &&)
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('recargo_vigencia');
        Schema::dropIfExists('recargo');
        Schema::dropIfExists('tarifa_distancia');
        Schema::dropIfExists('tarifa_rango');
        Schema::dropIfExists('tarifario');
    }
};
