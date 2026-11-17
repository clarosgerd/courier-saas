<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usuarios de LA EMPRESA courier -- viven en la BD del tenant, separados de los
 * super_admins del Admin SaaS (esos quedan en central_db, ver create_super_admins_table).
 * Los 5 roles son los que el charter describe para Admin Courier + app del mensajero
 * (T16 del plan): admin (gestion), operador (ventanilla/admision), despachador
 * (bodega/rutas), cajero (arqueo/COD), mensajero (app movil).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->enum('role', ['admin', 'operador', 'despachador', 'cajero', 'mensajero'])->default('mensajero');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};
