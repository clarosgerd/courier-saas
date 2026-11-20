<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fase 8 -- `chat`+`chat_mensaje` (sección 14 del .sql): chat interno central<->mensajero. `personal_id` -> `user_id`. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->foreignId('tarea_id')->nullable()->constrained('tarea')->nullOnDelete();
            $table->boolean('abierto')->default(true);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('chat_mensaje', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_id')->constrained('chat')->cascadeOnDelete();
            $table->enum('autor_tipo', ['MENSAJERO', 'CENTRAL']);
            $table->foreignId('autor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('tipo', ['TEXTO', 'FOTO', 'AUDIO', 'UBICACION'])->default('TEXTO');
            $table->text('texto')->nullable();
            $table->text('adjunto_url')->nullable();
            $table->timestampTz('enviado_en')->useCurrent();
            $table->timestampTz('leido_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_mensaje');
        Schema::dropIfExists('chat');
    }
};
