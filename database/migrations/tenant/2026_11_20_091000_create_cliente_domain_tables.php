<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1 (cont.) -- dominio "Clientes" de STAGE_CARGO_modelo_v5.sql sección 5,
 * adaptado a DB-por-tenant (sin tenant_id/RLS) y a Laravel:
 *
 * - `cliente.user_id` (nuevo, no está en el SQL original): el SQL asume un
 *   sistema de auth propio (`usuario`/`rol`/`permiso`, sección 3 del .sql) que
 *   NO se migra -- ya existe Sanctum + `users.role` + spatie/activitylog en
 *   este proyecto y cumple el mismo papel para el personal de la empresa; acá
 *   solo se necesita un enlace opcional al login web de un cliente/comercio.
 * - `cliente.tarifario_id` sin FK todavía: `tarifario` se crea en la fase 3
 *   (Tarifas). La columna queda nullable sin constraint hasta esa migración.
 * - `direccion.zona_reparto_id` sin FK todavía: `zona_reparto` se crea en la
 *   fase 5 (Operación de campo).
 * - Los CHECK del .sql que exigen documento/NIT según tipo_persona NO se
 *   migran tal cual: la demo real (T67, comercio "Tienda La Cosecha") ya
 *   existe sin esos datos -- se verificó contra la BD real antes de escribir
 *   esta migración. Se deja como validación de aplicación a futuro, no de BD.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipo_cliente', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 10)->unique();
            $table->string('descripcion', 60);
            $table->boolean('permite_credito')->default(false);
        });

        Schema::create('cliente', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('codigo', 20)->nullable();
            $table->enum('tipo_persona', ['NATURAL', 'CORPORATIVO'])->default('NATURAL');
            $table->string('nombre', 150);
            $table->string('razon_social', 200)->nullable();
            $table->string('tipo_documento_codigo', 5)->nullable();
            $table->foreign('tipo_documento_codigo')->references('codigo')->on('tipo_documento');
            $table->string('nro_documento', 20)->nullable();
            $table->string('complemento_doc', 5)->nullable();
            $table->string('nit', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('celular', 20)->nullable();
            $table->foreignId('tipo_cliente_id')->nullable()->constrained('tipo_cliente')->nullOnDelete();
            $table->unsignedBigInteger('tarifario_id')->nullable(); // FK en fase 3 (tarifario)
            $table->enum('modalidad_pago', ['PREPAGO', 'COLLECT', 'COD', 'CREDITO'])->default('PREPAGO');
            $table->decimal('limite_credito', 12, 2)->default(0);
            $table->smallInteger('dias_credito')->default(0);
            $table->boolean('expedidor_conocido')->default(false);
            $table->date('expedidor_conocido_vence')->nullable();
            $table->enum('estado', ['PENDIENTE', 'ACTIVO', 'RECHAZADO', 'BLOQUEADO', 'INACTIVO'])->default('PENDIENTE');
            $table->enum('canal_alta', ['WEB', 'MOSTRADOR', 'CALLCENTER', 'ADMIN'])->default('WEB');
            $table->foreignId('aprobado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('aprobado_en')->nullable();
            $table->text('motivo_rechazo')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('codigo');
        });

        // Unicidad del documento (NATURAL) y del NIT (CORPORATIVO), solo cuando
        // el dato realmente existe -- a diferencia del .sql original (NULLS NOT
        // DISTINCT sin más), acá se exige que el campo esté presente para no
        // colisionar entre clientes sin documento todavía (ver nota de arriba).
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX ux_cliente_documento ON cliente (tipo_documento_codigo, nro_documento, complemento_doc)
            WHERE tipo_persona = 'NATURAL' AND nro_documento IS NOT NULL AND deleted_at IS NULL
        SQL);
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX ux_cliente_nit ON cliente (nit)
            WHERE tipo_persona = 'CORPORATIVO' AND nit IS NOT NULL AND deleted_at IS NULL
        SQL);

        Schema::create('cliente_usuario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('cliente');
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('nombre', 120);
            $table->string('tipo_documento_codigo', 5)->nullable();
            $table->foreign('tipo_documento_codigo')->references('codigo')->on('tipo_documento');
            $table->string('nro_documento', 20)->nullable();
            $table->string('celular', 20)->nullable();
            $table->string('area', 80)->nullable();
            $table->boolean('puede_credito')->default(true);
            $table->foreignId('ciudad_id')->nullable()->constrained('ciudad')->nullOnDelete();
            $table->boolean('es_admin')->default(false);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('contacto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('cliente');
            $table->foreignId('cliente_usuario_id')->nullable()->constrained('cliente_usuario')->nullOnDelete();
            $table->string('nombre', 150);
            $table->string('empresa', 150)->nullable();
            $table->string('tipo_documento_codigo', 5)->nullable();
            $table->foreign('tipo_documento_codigo')->references('codigo')->on('tipo_documento');
            $table->string('nro_documento', 20)->nullable();
            $table->string('nit', 20)->nullable();
            $table->string('celular', 20)->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('direccion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->nullable()->constrained('cliente');
            $table->foreignId('cliente_usuario_id')->nullable()->constrained('cliente_usuario')->nullOnDelete();
            $table->foreignId('contacto_id')->nullable()->constrained('contacto')->nullOnDelete();
            $table->string('alias', 60)->nullable();
            $table->foreignId('ciudad_id')->constrained('ciudad');
            $table->string('calle', 200);
            $table->string('numero', 20)->nullable();
            $table->string('piso_depto', 40)->nullable();
            $table->string('zona_barrio', 80)->nullable();
            $table->text('referencia')->nullable();
            $table->geography('punto', subtype: 'point', srid: 4326);
            $table->unsignedBigInteger('zona_reparto_id')->nullable(); // FK en fase 5 (zona_reparto)
            $table->string('audio_url')->nullable();
            $table->string('foto_url')->nullable();
            $table->string('celular', 20)->nullable();
            $table->string('email')->nullable();
            $table->boolean('predeterminada')->default(false);
            $table->boolean('sirve_recojo')->default(true);
            $table->string('contacto_sitio', 150)->nullable();
            $table->string('celular_sitio', 20)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('ALTER TABLE direccion ADD CONSTRAINT direccion_pertenece_check CHECK (num_nonnulls(cliente_id, contacto_id) = 1)');

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX ux_direccion_pred_cliente ON direccion
            (cliente_id, coalesce(cliente_usuario_id, 0))
            WHERE predeterminada AND cliente_id IS NOT NULL AND deleted_at IS NULL
        SQL);
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX ux_direccion_pred_contacto ON direccion (contacto_id)
            WHERE predeterminada AND contacto_id IS NOT NULL AND deleted_at IS NULL
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('direccion');
        Schema::dropIfExists('contacto');
        Schema::dropIfExists('cliente_usuario');
        Schema::dropIfExists('cliente');
        Schema::dropIfExists('tipo_cliente');
    }
};
