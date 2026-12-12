<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Más de una jornada por día (turno nocturno, urgencias): después de cerrar la del día, el mensajero
 * puede iniciar otra. `turno` las numera dentro de la fecha (1, 2, ...).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jornada', function (Blueprint $table) {
            $table->unsignedSmallInteger('turno')->default(1)->after('fecha');
            $table->dropUnique(['user_id', 'fecha']);
            $table->unique(['user_id', 'fecha', 'turno']);
        });
    }

    public function down(): void
    {
        Schema::table('jornada', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'fecha', 'turno']);
            $table->unique(['user_id', 'fecha']);
            $table->dropColumn('turno');
        });
    }
};
