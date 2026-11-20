<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 6 (Transporte troncal y manifiestos) -- `transportista`+`itinerario`
 * (sección 12 del .sql). `tenant_vinculado_id` (interlínea con otra empresa
 * que también use STAGE-CARGO) no puede ser un FK real -- cada tenant es su
 * propia base (DB-por-tenant), no hay forma de referenciar una fila de OTRA
 * base desde acá; queda como el id (string) del tenant vinculado, sin
 * constraint, documentado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transportista', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 120);
            $table->string('abreviatura', 12);
            $table->string('tipo_transporte', 8);
            $table->foreign('tipo_transporte')->references('codigo')->on('tipo_transporte');
            $table->string('nit', 20)->nullable();
            $table->string('telefono', 20)->nullable();
            $table->string('contacto', 120)->nullable();
            $table->text('direccion')->nullable();
            $table->geography('ubicacion', subtype: 'point', srid: 4326)->nullable();
            $table->string('tenant_vinculado_id')->nullable(); // sin FK -- otra BD, ver nota arriba
            $table->boolean('activo')->default(true);
            $table->timestamp('created_at')->useCurrent();

            $table->unique('abreviatura');
        });

        Schema::create('itinerario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transportista_id')->constrained('transportista');
            $table->foreignId('sucursal_origen_id')->constrained('branches');
            $table->foreignId('sucursal_destino_id')->constrained('branches');
            $table->time('hora_salida');
            $table->time('hora_corte');
            $table->integer('minutos_transito');
            $table->date('vigente_desde')->default(now());
            $table->date('vigente_hasta')->nullable();
            $table->boolean('activo')->default(true);
        });
        DB::statement('ALTER TABLE itinerario ADD COLUMN dias_semana smallint[] NOT NULL');
        DB::statement('ALTER TABLE itinerario ADD CONSTRAINT itinerario_dias_check CHECK (dias_semana <@ ARRAY[1,2,3,4,5,6,7]::smallint[])');
    }

    public function down(): void
    {
        Schema::dropIfExists('itinerario');
        Schema::dropIfExists('transportista');
    }
};
