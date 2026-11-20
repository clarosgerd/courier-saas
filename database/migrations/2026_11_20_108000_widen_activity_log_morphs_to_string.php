<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bug real encontrado con Guia::create() (fase 2, UUID PK): spatie/activitylog
 * crea `subject_id`/`causer_id` como bigint (`nullableMorphs`), que ya se
 * sabía frágil para auditar `Tenant` (id string, ver nota en la sección de
 * T68 del brain doc de courier-saas) -- ahora bloquea directamente cualquier
 * `Guia::create()` porque `LogsActivity` intenta insertar un UUID en una
 * columna bigint. String cubre ambos casos (bigint como texto, UUID como
 * texto) sin perder nada de lo que ya había.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->string('subject_id')->nullable()->change();
            $table->string('causer_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->unsignedBigInteger('subject_id')->nullable()->change();
            $table->unsignedBigInteger('causer_id')->nullable()->change();
        });
    }
};
