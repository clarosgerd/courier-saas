<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Login web de la empresa ({empresa}.courier-saas.test/login): el admin creado al aprobar una
 * empresa recibe una contraseña temporal (StageBACK + correo) -- con esto el panel lo obliga a
 * elegir una propia antes de dejarlo seguir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('debe_cambiar_password')->default(false)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('debe_cambiar_password');
        });
    }
};
