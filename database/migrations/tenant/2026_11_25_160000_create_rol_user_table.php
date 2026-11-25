<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-04 — varios roles por usuario. `users.role` sigue siendo el rol PRINCIPAL (define
 * quién es: mensajero, comercio, admin… para la lógica que depende de eso); `rol_user` guarda los
 * roles ADICIONALES, que suman permisos. Permisos efectivos = unión de todos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rol_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('rol_id')->constrained('rol')->cascadeOnDelete();
            $table->primary(['user_id', 'rol_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rol_user');
    }
};
