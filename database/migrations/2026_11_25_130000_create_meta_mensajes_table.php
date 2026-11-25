<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADM-15 · Webhook de Meta (central): el número de WhatsApp es uno para toda la plataforma y Meta
 * llama a una sola URL, así que acá queda a qué empresa pertenece cada mensaje que mandamos
 * (wamid → tenant). Con eso el webhook enruta los estados (entregado, leído, fallido) y las
 * respuestas a botones a la notificación de la empresa que corresponde.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_mensajes', function (Blueprint $table) {
            $table->string('wamid', 191)->primary();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('notificacion_id')->nullable();
            $table->string('telefono', 20);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['telefono', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_mensajes');
    }
};
