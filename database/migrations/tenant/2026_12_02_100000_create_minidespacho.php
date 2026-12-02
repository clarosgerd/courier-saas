<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Minidespachos (modelo v14): el traspaso de correspondencia entre la oficina y un mensajero.
 * Reemplaza a `acta_vehiculo`.
 *
 * - REPARTO: la oficina lo arma el día anterior por ruta (LOG-18) y el mensajero lo recibe temprano
 *   (MSG-05) en forma teórica, física o aleatoria.
 * - RECOLECCION: el mensajero lo arma al cerrar la jornada con lo recogido y lo no entregado
 *   (MSG-16) y la oficina lo recibe en la playa de descarga (LOG-19), teórica o física.
 *
 * En cada ítem: `agregado_en` es cuando quien lo arma lo sumó y `leido_en` cuando quien lo recibe lo
 * leyó. Las lecturas (`lectura.minidespacho_id`) quedan como historial.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE IF NOT EXISTS minidespacho_numero_seq');
        Schema::create('minidespacho', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('numero')->unique()->default(DB::raw("nextval('minidespacho_numero_seq')"));
            $table->string('tipo', 12);
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('vehiculo_id')->nullable()->constrained('vehiculo')->nullOnDelete();
            $table->foreignId('zona_id')->nullable()->constrained('zona_reparto')->nullOnDelete();
            $table->foreignId('ruta_id')->nullable()->constrained('ruta')->nullOnDelete();
            $table->foreignId('jornada_id')->nullable()->constrained('jornada')->nullOnDelete();
            $table->date('fecha');
            $table->string('estado', 16)->default('EN_PREPARACION');
            $table->foreignId('preparado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('preparado_en')->nullable();
            $table->string('modo_recepcion', 10)->nullable();
            $table->smallInteger('muestra_pct')->nullable();
            $table->foreignId('recibido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('recibido_en')->nullable();
            $table->timestampTz('salio_en')->nullable();
            $table->foreignId('arqueo_id')->nullable()->constrained('arqueo')->nullOnDelete();
            $table->text('observaciones')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['sucursal_id', 'fecha']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE minidespacho
              ADD CONSTRAINT minidespacho_tipo_check CHECK (tipo IN ('REPARTO', 'RECOLECCION')),
              ADD CONSTRAINT minidespacho_estado_check CHECK (estado IN ('EN_PREPARACION', 'LISTO', 'RECIBIDO', 'CON_DIFERENCIAS', 'ANULADO')),
              ADD CONSTRAINT minidespacho_modo_check CHECK (modo_recepcion IS NULL OR modo_recepcion IN ('TEORICA', 'FISICA', 'ALEATORIA')),
              ADD CONSTRAINT minidespacho_muestra_check CHECK (muestra_pct IS NULL OR muestra_pct BETWEEN 1 AND 100)
            SQL);
        // Un minidespacho de reparto por ruta y uno de recolección por jornada (los anulados no cuentan).
        DB::statement("CREATE UNIQUE INDEX minidespacho_ruta_unique ON minidespacho (ruta_id) WHERE tipo = 'REPARTO' AND estado <> 'ANULADO'");
        DB::statement("CREATE UNIQUE INDEX minidespacho_jornada_unique ON minidespacho (jornada_id) WHERE tipo = 'RECOLECCION' AND estado <> 'ANULADO'");

        Schema::create('minidespacho_item', function (Blueprint $table) {
            $table->foreignId('minidespacho_id')->constrained('minidespacho')->cascadeOnDelete();
            $table->foreignUuid('pieza_id')->constrained('pieza');
            $table->boolean('en_muestra')->default(false);
            $table->string('estado', 16)->default('INCLUIDO');
            $table->timestampTz('agregado_en')->nullable();
            $table->timestampTz('leido_en')->nullable();
            $table->string('motivo', 20)->nullable();
            $table->text('observacion')->nullable();
            $table->foreignId('observado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->primary(['minidespacho_id', 'pieza_id']);
            $table->index('pieza_id');
        });
        DB::statement("ALTER TABLE minidespacho_item ADD CONSTRAINT minidespacho_item_estado_check CHECK (estado IN ('INCLUIDO', 'RECIBIDO_TEORICO', 'RECIBIDO', 'FALTANTE', 'SOBRANTE'))");

        Schema::table('lectura', function (Blueprint $table) {
            $table->foreignId('minidespacho_id')->nullable()->constrained('minidespacho')->nullOnDelete();
        });
        // El acta de carga y descarga se reemplaza por el minidespacho.
        Schema::table('lectura', function (Blueprint $table) {
            $table->dropForeign(['acta_id']);
            $table->dropColumn('acta_id');
        });
        Schema::dropIfExists('acta_vehiculo');
    }

    public function down(): void
    {
        Schema::create('acta_vehiculo', function (Blueprint $table) {
            $table->id();
            $table->enum('tipo', ['CARGA', 'DESCARGA']);
            $table->foreignId('jornada_id')->constrained('jornada');
            $table->foreignId('ruta_id')->nullable()->constrained('ruta')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('operador_id')->nullable()->constrained('users')->nullOnDelete();
            $table->integer('piezas_esperadas')->default(0);
            $table->integer('piezas_leidas')->default(0);
            $table->jsonb('faltantes')->nullable();
            $table->text('observaciones')->nullable();
            $table->enum('estado', ['ABIERTA', 'CERRADA', 'CON_DIFERENCIA'])->default('ABIERTA');
            $table->timestampTz('confirmado_mensajero_en')->nullable();
            $table->timestampTz('confirmado_operador_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::table('lectura', function (Blueprint $table) {
            $table->dropConstrainedForeignId('minidespacho_id');
            $table->foreignId('acta_id')->nullable()->constrained('acta_vehiculo')->nullOnDelete();
        });
        Schema::dropIfExists('minidespacho_item');
        Schema::dropIfExists('minidespacho');
        DB::statement('DROP SEQUENCE IF EXISTS minidespacho_numero_seq');
    }
};
