<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MSG-19 Observar envío y LOG-17 Envíos observados y división de guías (modelo v14).
 *
 * - `observacion_envio`: lo que reportan el mensajero, la oficina, el mostrador o el cliente sobre un
 *   envío mal confeccionado, con foto, y cómo se resolvió (dividida, reclasificada, sin cambio,
 *   devuelta o retenida, con el enlace a la guía nueva).
 * - `guia.dividida_de_id`: la guía de la que salió una guía nueva al dividirla.
 */
return new class extends Migration
{
    private const NUEVOS = [
        'mensajero' => ['envio.observar'],
        'despachador' => ['observaciones.gestionar'],
        'operador' => ['observaciones.gestionar'],
    ];

    public function up(): void
    {
        Schema::create('observacion_envio', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->foreignUuid('pieza_id')->nullable()->constrained('pieza')->nullOnDelete();
            $table->string('origen', 10);
            $table->foreignId('minidespacho_id')->nullable()->constrained('minidespacho')->nullOnDelete();
            $table->string('tipo', 26);
            $table->text('detalle');
            $table->text('foto_url')->nullable();
            $table->text('nota_voz_url')->nullable();
            $table->string('estado', 10)->default('ABIERTA');
            $table->string('resolucion', 14)->nullable();
            $table->text('motivo_resolucion')->nullable();
            $table->foreignUuid('guia_nueva_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->timestampTz('cliente_notificado_en')->nullable();
            $table->foreignId('reportada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reportada_en')->useCurrent();
            $table->foreignId('resuelta_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resuelta_en')->nullable();
            $table->index('guia_id');
        });
        DB::statement(<<<'SQL'
            ALTER TABLE observacion_envio
              ADD CONSTRAINT observacion_envio_origen_check CHECK (origen IN ('MENSAJERO', 'LOG', 'MOSTRADOR', 'CLIENTE')),
              ADD CONSTRAINT observacion_envio_tipo_check CHECK (tipo IN ('CONTENIDO_SOLO_TERRESTRE', 'TIPO_ENVIO_INCORRECTO', 'PESO_O_MEDIDAS',
                'EMBALAJE_INADECUADO', 'CONTENIDO_PROHIBIDO', 'DANADO', 'OTRO')),
              ADD CONSTRAINT observacion_envio_estado_check CHECK (estado IN ('ABIERTA', 'RESUELTA', 'ANULADA')),
              ADD CONSTRAINT observacion_envio_resolucion_check CHECK (resolucion IS NULL OR resolucion IN ('DIVIDIDA', 'RECLASIFICADA', 'SIN_CAMBIO', 'DEVUELTA', 'RETENIDA'))
            SQL);
        DB::statement("CREATE INDEX observacion_envio_abierta_idx ON observacion_envio (estado) WHERE estado = 'ABIERTA'");

        Schema::table('guia', function (Blueprint $table) {
            $table->foreignUuid('dividida_de_id')->nullable()->constrained('guia')->nullOnDelete();
        });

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
        DB::table('rol_permiso')->whereIn('permiso', ['envio.observar', 'observaciones.gestionar'])->delete();
        Schema::table('guia', fn (Blueprint $table) => $table->dropConstrainedForeignId('dividida_de_id'));
        Schema::dropIfExists('observacion_envio');
    }
};
