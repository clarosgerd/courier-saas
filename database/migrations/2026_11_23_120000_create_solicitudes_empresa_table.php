<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de autoservicio (courier-saas.test/registro). Central: una empresa courier pide el
 * alta y queda `pendiente` -- la BD del tenant recién se crea cuando un super admin la aprueba en
 * StageBACK (crear una BD Postgres por cada envío de un formulario público sería abusable).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitudes_empresa', function (Blueprint $table) {
            $table->id();
            $table->string('nombre_empresa', 150);
            $table->string('slug', 50);
            $table->string('contacto_nombre', 150);
            $table->string('email', 150);
            $table->string('telefono', 30)->nullable();
            $table->string('ciudad', 100)->nullable();
            $table->text('mensaje')->nullable();
            $table->string('estado', 20)->default('pendiente')->index(); // pendiente | aprobada | rechazada
            $table->text('motivo_rechazo')->nullable();
            $table->string('tenant_id')->nullable();
            $table->foreign('tenant_id')->references('id')->on('tenants')->nullOnDelete();
            $table->foreignId('revisado_por')->nullable()->constrained('super_admins')->nullOnDelete();
            $table->timestamp('revisado_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_empresa');
    }
};
