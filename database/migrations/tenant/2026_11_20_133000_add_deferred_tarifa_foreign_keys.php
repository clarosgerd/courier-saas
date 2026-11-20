<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3 -- cierra los 2 FK que quedaron pendientes porque `servicio`/
 * `tarifario` no existían todavía: `guia.servicio_id` (desde la fase 2) y
 * `cliente.tarifario_id` (desde la fase 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guia', function (Blueprint $table) {
            $table->foreign('servicio_id')->references('id')->on('servicio')->nullOnDelete();
        });

        Schema::table('cliente', function (Blueprint $table) {
            $table->foreign('tarifario_id')->references('id')->on('tarifario')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('guia', function (Blueprint $table) {
            $table->dropForeign(['servicio_id']);
        });
        Schema::table('cliente', function (Blueprint $table) {
            $table->dropForeign(['tarifario_id']);
        });
    }
};
