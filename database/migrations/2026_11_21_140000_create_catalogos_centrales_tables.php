<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageBACK -- catálogos/plantillas realmente centralizados (4.6): el
 * maestro vive en central_db y se empuja a cada tenant con
 * `SincronizarCatalogoCentralAction` (push on-demand, decisión del
 * usuario) -- nunca se lee en vivo desde el tenant, cada empresa sigue con
 * su copia física propia (DB-por-tenant ya decidido el 20/11).
 *
 * Mismos nombres de tabla que sus contrapartes en `database/migrations/
 * tenant/` -- viven en bases distintas (no hay colisión real) y así
 * `CatalogoCentralRegistry` puede usar una sola clave para central y
 * tenant. Sembrado con los mismos valores que ya tienen las migraciones de
 * tenant (fases 1 y 2 de STAGE-CARGO) para que el maestro arranque
 * exactamente en sync con las empresas existentes. `estado_tracking_tenant`
 * (override *por empresa*) queda afuera a propósito -- es lo opuesto de
 * "centralizado". `plantilla_notificacion` arranca vacía en ambos lados
 * por igual (nunca tuvo semilla).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pais', function (Blueprint $table) {
            $table->char('codigo', 2)->primary();
            $table->string('nombre', 80);
            $table->string('prefijo_tel', 5)->nullable();
        });

        Schema::create('ciudad', function (Blueprint $table) {
            $table->id();
            $table->char('codigo', 3)->unique();
            $table->string('nombre', 80);
            $table->string('departamento', 60)->nullable();
            $table->char('pais_codigo', 2);
            $table->foreign('pais_codigo')->references('codigo')->on('pais');
            $table->string('zona_horaria', 40)->default('America/La_Paz');
            $table->boolean('activo')->default(true);
        });

        Schema::create('tipo_documento', function (Blueprint $table) {
            $table->string('codigo', 5)->primary();
            $table->string('descripcion', 60);
        });

        Schema::create('estado_tracking', function (Blueprint $table) {
            $table->char('codigo', 3)->primary();
            $table->string('nombre_interno', 60);
            $table->string('nombre_publico', 40);
            $table->boolean('visible_publico')->default(true);
            $table->smallInteger('orden');
            $table->boolean('es_final')->default(false);
        });

        Schema::create('motivo_no_entrega', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 10)->unique();
            $table->string('descripcion', 120);
            $table->boolean('reprogramable')->default(true);
        });

        Schema::create('tipo_carga', function (Blueprint $table) {
            $table->string('codigo', 10)->primary();
            $table->string('descripcion', 80);
            $table->boolean('restringida')->default(false);
            $table->boolean('prohibida_aerea')->default(false);
        });

        Schema::create('tipo_embalaje', function (Blueprint $table) {
            $table->string('codigo', 10)->primary();
            $table->string('descripcion', 80);
            $table->boolean('requiere_dimensiones')->default(true);
            $table->decimal('peso_maximo_kg', 10, 2)->nullable();
        });

        Schema::create('plantilla_notificacion', function (Blueprint $table) {
            $table->id();
            $table->string('evento', 30);
            $table->enum('canal', ['WHATSAPP', 'EMAIL', 'PUSH', 'SMS']);
            $table->string('plantilla_ext', 80)->nullable();
            $table->text('cuerpo');
            $table->boolean('activa')->default(true);

            $table->unique(['evento', 'canal']);
        });

        DB::table('pais')->insert(['codigo' => 'BO', 'nombre' => 'Bolivia', 'prefijo_tel' => '+591']);

        DB::table('ciudad')->insert([
            ['codigo' => 'LPB', 'nombre' => 'La Paz', 'departamento' => 'La Paz', 'pais_codigo' => 'BO'],
            ['codigo' => 'VVI', 'nombre' => 'Santa Cruz', 'departamento' => 'Santa Cruz', 'pais_codigo' => 'BO'],
            ['codigo' => 'CBB', 'nombre' => 'Cochabamba', 'departamento' => 'Cochabamba', 'pais_codigo' => 'BO'],
            ['codigo' => 'SRE', 'nombre' => 'Sucre', 'departamento' => 'Chuquisaca', 'pais_codigo' => 'BO'],
            ['codigo' => 'ORU', 'nombre' => 'Oruro', 'departamento' => 'Oruro', 'pais_codigo' => 'BO'],
            ['codigo' => 'POI', 'nombre' => 'Potosí', 'departamento' => 'Potosí', 'pais_codigo' => 'BO'],
            ['codigo' => 'TJA', 'nombre' => 'Tarija', 'departamento' => 'Tarija', 'pais_codigo' => 'BO'],
            ['codigo' => 'TDD', 'nombre' => 'Trinidad', 'departamento' => 'Beni', 'pais_codigo' => 'BO'],
            ['codigo' => 'CIJ', 'nombre' => 'Cobija', 'departamento' => 'Pando', 'pais_codigo' => 'BO'],
        ]);

        DB::table('tipo_documento')->insert([
            ['codigo' => 'CI', 'descripcion' => 'Cédula de identidad'],
            ['codigo' => 'NIT', 'descripcion' => 'Número de identificación tributaria'],
            ['codigo' => 'PAS', 'descripcion' => 'Pasaporte'],
            ['codigo' => 'CEX', 'descripcion' => 'Cédula de extranjero'],
        ]);

        DB::table('estado_tracking')->insert([
            ['codigo' => 'PRE', 'nombre_interno' => 'Pre-guía en borrador', 'nombre_publico' => 'Registrado', 'visible_publico' => false, 'orden' => 10, 'es_final' => false],
            ['codigo' => 'RAS', 'nombre_interno' => 'Recojo solicitado', 'nombre_publico' => 'Por recoger', 'visible_publico' => true, 'orden' => 20, 'es_final' => false],
            ['codigo' => 'REC', 'nombre_interno' => 'Recogido', 'nombre_publico' => 'Recogido', 'visible_publico' => true, 'orden' => 30, 'es_final' => false],
            ['codigo' => 'ALO', 'nombre_interno' => 'Recibido en almacén origen', 'nombre_publico' => 'En proceso', 'visible_publico' => true, 'orden' => 40, 'es_final' => false],
            ['codigo' => 'CON', 'nombre_interno' => 'Consolidado en saca o ULD', 'nombre_publico' => 'En proceso', 'visible_publico' => false, 'orden' => 50, 'es_final' => false],
            ['codigo' => 'DES', 'nombre_interno' => 'Despachado', 'nombre_publico' => 'En tránsito', 'visible_publico' => true, 'orden' => 60, 'es_final' => false],
            ['codigo' => 'VUE', 'nombre_interno' => 'Embarcado en vuelo o vehículo troncal', 'nombre_publico' => 'En tránsito', 'visible_publico' => false, 'orden' => 70, 'es_final' => false],
            ['codigo' => 'HUB', 'nombre_interno' => 'En hub de tránsito', 'nombre_publico' => 'En tránsito', 'visible_publico' => false, 'orden' => 75, 'es_final' => false],
            ['codigo' => 'ARR', 'nombre_interno' => 'Arribado a ciudad destino', 'nombre_publico' => 'En tránsito', 'visible_publico' => true, 'orden' => 80, 'es_final' => false],
            ['codigo' => 'ALD', 'nombre_interno' => 'Desconsolidado en almacén destino', 'nombre_publico' => 'En tránsito', 'visible_publico' => false, 'orden' => 90, 'es_final' => false],
            ['codigo' => 'RUT', 'nombre_interno' => 'En ruta de entrega', 'nombre_publico' => 'En camino', 'visible_publico' => true, 'orden' => 100, 'es_final' => false],
            ['codigo' => 'NEN', 'nombre_interno' => 'Intento de entrega fallido', 'nombre_publico' => 'Reprogramado', 'visible_publico' => true, 'orden' => 110, 'es_final' => false],
            ['codigo' => 'ENT', 'nombre_interno' => 'Entregado', 'nombre_publico' => 'Entregado', 'visible_publico' => true, 'orden' => 120, 'es_final' => true],
            ['codigo' => 'CUS', 'nombre_interno' => 'En custodia', 'nombre_publico' => 'En custodia', 'visible_publico' => true, 'orden' => 125, 'es_final' => false],
            ['codigo' => 'DEV', 'nombre_interno' => 'En devolución al remitente', 'nombre_publico' => 'Devolución', 'visible_publico' => true, 'orden' => 130, 'es_final' => false],
            ['codigo' => 'ANU', 'nombre_interno' => 'Anulado', 'nombre_publico' => 'Anulado', 'visible_publico' => true, 'orden' => 140, 'es_final' => true],
        ]);

        DB::table('motivo_no_entrega')->insert([
            ['codigo' => 'AUS', 'descripcion' => 'Destinatario ausente', 'reprogramable' => true],
            ['codigo' => 'DIR', 'descripcion' => 'Dirección incorrecta o incompleta', 'reprogramable' => true],
            ['codigo' => 'REH', 'descripcion' => 'Destinatario rechaza el envío', 'reprogramable' => false],
            ['codigo' => 'COB', 'descripcion' => 'No paga el monto por cobrar o COD', 'reprogramable' => true],
            ['codigo' => 'ACC', 'descripcion' => 'Zona inaccesible o insegura', 'reprogramable' => true],
            ['codigo' => 'CER', 'descripcion' => 'Local cerrado', 'reprogramable' => true],
        ]);

        DB::table('tipo_carga')->insert([
            ['codigo' => 'DOC', 'descripcion' => 'Documentos', 'restringida' => false, 'prohibida_aerea' => false],
            ['codigo' => 'PAQ', 'descripcion' => 'Paquete', 'restringida' => false, 'prohibida_aerea' => false],
            ['codigo' => 'CARGA', 'descripcion' => 'Carga general', 'restringida' => false, 'prohibida_aerea' => false],
            ['codigo' => 'VALOR', 'descripcion' => 'Valores', 'restringida' => true, 'prohibida_aerea' => false],
            ['codigo' => 'PEREC', 'descripcion' => 'Perecible', 'restringida' => true, 'prohibida_aerea' => false],
            ['codigo' => 'AVI', 'descripcion' => 'Animales vivos', 'restringida' => true, 'prohibida_aerea' => false],
            ['codigo' => 'HUM', 'descripcion' => 'Restos humanos', 'restringida' => true, 'prohibida_aerea' => false],
            ['codigo' => 'PELIG', 'descripcion' => 'Mercancía peligrosa', 'restringida' => true, 'prohibida_aerea' => true],
        ]);

        DB::table('tipo_embalaje')->insert([
            ['codigo' => 'SOBRE', 'descripcion' => 'Sobre', 'requiere_dimensiones' => false, 'peso_maximo_kg' => 1.00],
            ['codigo' => 'CAJA', 'descripcion' => 'Caja', 'requiere_dimensiones' => true, 'peso_maximo_kg' => null],
            ['codigo' => 'BOLSA', 'descripcion' => 'Bolsa', 'requiere_dimensiones' => true, 'peso_maximo_kg' => null],
            ['codigo' => 'TUBO', 'descripcion' => 'Tubo', 'requiere_dimensiones' => true, 'peso_maximo_kg' => null],
            ['codigo' => 'PALLET', 'descripcion' => 'Pallet', 'requiere_dimensiones' => true, 'peso_maximo_kg' => null],
            ['codigo' => 'OTRO', 'descripcion' => 'Otro', 'requiere_dimensiones' => true, 'peso_maximo_kg' => null],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('plantilla_notificacion');
        Schema::dropIfExists('tipo_embalaje');
        Schema::dropIfExists('tipo_carga');
        Schema::dropIfExists('motivo_no_entrega');
        Schema::dropIfExists('estado_tracking');
        Schema::dropIfExists('tipo_documento');
        Schema::dropIfExists('ciudad');
        Schema::dropIfExists('pais');
    }
};
