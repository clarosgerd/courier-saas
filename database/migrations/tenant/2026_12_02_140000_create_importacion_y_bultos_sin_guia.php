<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageLOG · LOG-20 Importación de manifiestos y LOG-21 Bultos sin guía (v14).
 *
 * - `importacion_manifiesto` / `importacion_fila`: el Excel de una sucursal de origen, una fila por
 *   envío con sus errores; al confirmar, la guía creada.
 * - `bulto_sin_guia`: lo que llega sin guía en el sistema (código provisional SG-000001), retenido
 *   hasta que la sucursal de origen lo regulariza (REGISTRADO, con su guía) o se devuelve.
 */
return new class extends Migration
{
    private const NUEVOS = [
        'despachador' => ['importacion.manifiestos', 'bultos_sin_guia.gestionar'],
        'operador' => ['importacion.manifiestos', 'bultos_sin_guia.gestionar'],
    ];

    public function up(): void
    {
        Schema::create('importacion_manifiesto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->string('origen', 6)->default('EXCEL');
            $table->string('archivo_url', 300);
            $table->string('estado', 12)->default('CARGADO');
            $table->integer('filas_total')->default(0);
            $table->integer('filas_validas')->default(0);
            $table->integer('filas_error')->default(0);
            $table->integer('guias_creadas')->default(0);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreignId('confirmado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmado_en')->nullable();
        });
        DB::statement("ALTER TABLE importacion_manifiesto ADD CONSTRAINT importacion_manifiesto_origen_check CHECK (origen IN ('EXCEL', 'FOTO')),
            ADD CONSTRAINT importacion_manifiesto_estado_check CHECK (estado IN ('CARGADO', 'VALIDADO', 'CON_ERRORES', 'CONFIRMADO', 'ANULADO'))");

        Schema::create('importacion_fila', function (Blueprint $table) {
            $table->foreignId('importacion_id')->constrained('importacion_manifiesto')->cascadeOnDelete();
            $table->integer('nro_fila');
            $table->jsonb('datos');
            $table->jsonb('errores')->default('[]');
            $table->string('estado', 10)->default('PENDIENTE');
            $table->decimal('confianza_ocr', 4, 3)->nullable();
            $table->foreignId('revisada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->primary(['importacion_id', 'nro_fila']);
        });
        DB::statement("ALTER TABLE importacion_fila ADD CONSTRAINT importacion_fila_estado_check CHECK (estado IN ('PENDIENTE', 'VALIDA', 'ERROR', 'CREADA', 'OMITIDA'))");

        DB::statement('CREATE SEQUENCE bulto_sin_guia_seq');
        Schema::create('bulto_sin_guia', function (Blueprint $table) {
            $table->id();
            $table->string('codigo_provisional', 20)->unique();
            $table->foreignId('sucursal_origen_id')->constrained('branches');
            $table->foreignId('sucursal_recepcion_id')->constrained('branches');
            $table->foreignId('despacho_id')->nullable()->constrained('despacho')->nullOnDelete();
            $table->text('descripcion')->nullable();
            $table->text('datos_visibles')->nullable();
            $table->string('foto_url', 300);
            $table->string('estado', 12)->default('RETENIDO');
            $table->foreignUuid('guia_id')->nullable()->unique()->constrained('guia')->nullOnDelete();
            $table->string('motivo_devolucion', 300)->nullable();
            $table->foreignId('detectado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('detectado_en')->useCurrent();
            $table->foreignId('regularizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('regularizado_en')->nullable();
            $table->index(['estado', 'sucursal_origen_id']);
        });
        DB::statement("ALTER TABLE bulto_sin_guia ADD CONSTRAINT bulto_sin_guia_estado_check CHECK (estado IN ('RETENIDO', 'REGISTRADO', 'DEVUELTO')),
            ADD CONSTRAINT bulto_sin_guia_registrado_check CHECK (estado <> 'REGISTRADO' OR guia_id IS NOT NULL)");

        foreach (self::NUEVOS as $rol => $permisos) {
            $id = DB::table('rol')->where('codigo', $rol)->value('id');
            foreach ($id ? $permisos : [] as $p) {
                if (CatalogoPermisos::existe($p)) {
                    DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->whereIn('permiso', ['importacion.manifiestos', 'bultos_sin_guia.gestionar'])->delete();
        Schema::dropIfExists('bulto_sin_guia');
        DB::statement('DROP SEQUENCE IF EXISTS bulto_sin_guia_seq');
        Schema::dropIfExists('importacion_fila');
        Schema::dropIfExists('importacion_manifiesto');
    }
};
