<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1 de la migración al dominio STAGE-CARGO (docs/Cargo/) -- catálogos
 * globales tomados de STAGE_CARGO_modelo_v5.sql sección 1 y 18, sin tenant_id
 * (cada tenant ya es su propia BD con stancl/tenancy, no hace falta la
 * columna ni Row Level Security -- ver plan aprobado 20/11).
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
            $table->geography('centro', subtype: 'point', srid: 4326)->nullable();
            $table->boolean('activo')->default(true);
        });

        Schema::create('tipo_documento', function (Blueprint $table) {
            $table->string('codigo', 5)->primary();
            $table->string('descripcion', 60);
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
    }

    public function down(): void
    {
        Schema::dropIfExists('ciudad');
        Schema::dropIfExists('tipo_documento');
        Schema::dropIfExists('pais');
    }
};
