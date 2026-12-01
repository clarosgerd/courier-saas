<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Convenio entre empresas general (modelo v14) y envío encadenado (StageBOX · BOX-05, StageLOG · LOG-23).
 *
 * - `convenio_interlinea` (en la base de la empresa que presta el servicio) deja de ser solo
 *   courier → aerolínea: empresa de origen, tipo (AEREO: sacas en vuelos; ENTREGA: último tramo al
 *   interior) y ciudades que atiende.
 * - `convenio_saliente` (en la base de quien pide el servicio): las empresas a las que pidió convenio.
 * - `envio_encadenado`: el mismo envío visto desde cada lado (rol ORIGEN en la empresa que lo manda,
 *   DESTINO en la courier que lo entrega), con la guía propia y la de la otra empresa.
 * - Estados de tracking del casillero del modelo v14: MIA, EMB, ADU, LIB y TRF.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('estado_tracking')->insertOrIgnore([
            ['codigo' => 'MIA', 'nombre_interno' => 'Recibido en warehouse del exterior', 'nombre_publico' => 'En Miami', 'visible_publico' => true, 'orden' => 12, 'es_final' => false],
            ['codigo' => 'EMB', 'nombre_interno' => 'Embarcado en tránsito internacional', 'nombre_publico' => 'En tránsito internacional', 'visible_publico' => true, 'orden' => 61, 'es_final' => false],
            ['codigo' => 'ADU', 'nombre_interno' => 'En aduana', 'nombre_publico' => 'En aduana', 'visible_publico' => true, 'orden' => 63, 'es_final' => false],
            ['codigo' => 'LIB', 'nombre_interno' => 'Liberado de aduana', 'nombre_publico' => 'Liberado de aduana', 'visible_publico' => true, 'orden' => 65, 'es_final' => false],
            ['codigo' => 'TRF', 'nombre_interno' => 'Transferido a la courrier del interior', 'nombre_publico' => 'En camino a su ciudad', 'visible_publico' => true, 'orden' => 105, 'es_final' => false],
        ]);

        Schema::table('convenio_interlinea', function (Blueprint $table) {
            $table->renameColumn('courier_tenant_id', 'tenant_origen_id');
            $table->renameColumn('courier_nombre', 'origen_nombre');
            $table->renameColumn('courier_nit', 'origen_nit');
            $table->renameColumn('courier_telefono', 'origen_telefono');
        });
        Schema::table('convenio_interlinea', function (Blueprint $table) {
            $table->dropUnique('convenio_interlinea_courier_tenant_id_unique');
            $table->enum('tipo', ['AEREO', 'ENTREGA'])->default('AEREO');
            /** Códigos de las ciudades que atiende (ENTREGA). */
            $table->jsonb('ciudades_destino')->nullable();
            $table->unique(['tenant_origen_id', 'tipo']);
        });
        Schema::table('interlinea_envio', fn (Blueprint $table) => $table->renameColumn('courier_tenant_id', 'tenant_origen_id'));

        Schema::create('convenio_saliente', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_destino_id');
            $table->string('destino_nombre', 150);
            $table->enum('tipo', ['AEREO', 'ENTREGA']);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['tenant_destino_id', 'tipo']);
        });

        Schema::create('envio_encadenado', function (Blueprint $table) {
            $table->id();
            $table->enum('rol', ['ORIGEN', 'DESTINO']);
            $table->string('tenant_contraparte_id');
            $table->string('contraparte_nombre', 150);
            /** Id de este mismo envío en la base de la otra empresa. */
            $table->unsignedBigInteger('contraparte_envio_id')->nullable();
            /** ORIGEN: paquetes y guías propias que se mandan; DESTINO: códigos de los bultos. */
            $table->jsonb('paquetes');
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->uuid('guia_contraparte_id')->nullable();
            $table->string('guia_contraparte_numero', 30)->nullable();
            $table->jsonb('destinatario');
            $table->char('ciudad_destino', 3);
            $table->smallInteger('piezas');
            $table->decimal('peso_kg', 10, 2);
            /** INCLUIDO: el tramo lo paga la empresa de origen (a crédito); CLIENTE: lo cobra la courier al entregar. */
            $table->enum('quien_paga', ['INCLUIDO', 'CLIENTE'])->default('INCLUIDO');
            $table->enum('estado', ['SOLICITADO', 'ACEPTADO', 'RECHAZADO'])->default('SOLICITADO');
            $table->text('motivo_rechazo')->nullable();
            $table->char('ultimo_estado_contraparte', 3)->nullable();
            $table->char('token_publico', 32)->unique();
            $table->timestampTz('solicitado_en')->useCurrent();
            $table->timestampTz('resuelto_en')->nullable();
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['rol', 'estado']);
        });

        foreach (['operador_box' => ['box.interior'], 'admin' => [], 'despachador' => ['convenio.gestionar']] as $rol => $permisos) {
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
        DB::table('rol_permiso')->whereIn('permiso', ['box.interior', 'convenio.gestionar'])->delete();
        Schema::dropIfExists('envio_encadenado');
        Schema::dropIfExists('convenio_saliente');
        Schema::table('interlinea_envio', fn (Blueprint $table) => $table->renameColumn('tenant_origen_id', 'courier_tenant_id'));
        Schema::table('convenio_interlinea', function (Blueprint $table) {
            $table->dropUnique(['tenant_origen_id', 'tipo']);
            $table->dropColumn(['tipo', 'ciudades_destino']);
        });
        Schema::table('convenio_interlinea', function (Blueprint $table) {
            $table->renameColumn('tenant_origen_id', 'courier_tenant_id');
            $table->renameColumn('origen_nombre', 'courier_nombre');
            $table->renameColumn('origen_nit', 'courier_nit');
            $table->renameColumn('origen_telefono', 'courier_telefono');
            $table->unique('courier_tenant_id');
        });
        DB::table('estado_tracking')->whereIn('codigo', ['MIA', 'EMB', 'ADU', 'LIB', 'TRF'])->delete();
    }
};
