<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 8 (Comunicación y autogestión del destinatario) -- `plantilla_notificacion`+
 * `notificacion` (sección 14 del .sql). No reemplaza a `notification_logs`/
 * `NotificationLog` (T20, activo: `LogNotificationSent`/`LogNotificationFailed`
 * lo siguen alimentando) -- es un concepto más rico (plantillas por evento,
 * reintentos con `proveedor_id`) que queda en paralelo, mismo criterio que
 * las fases 6-7.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plantilla_notificacion', function (Blueprint $table) {
            $table->id();
            $table->string('evento', 30);
            $table->enum('canal', ['WHATSAPP', 'EMAIL', 'PUSH', 'SMS']);
            $table->string('plantilla_ext', 80)->nullable();
            $table->text('cuerpo');
            $table->boolean('activa')->default(true);

            $table->unique(['evento', 'canal']);
        });

        Schema::create('notificacion', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->foreignId('plantilla_id')->nullable()->constrained('plantilla_notificacion')->nullOnDelete();
            $table->enum('canal', ['WHATSAPP', 'EMAIL', 'PUSH', 'SMS']);
            $table->string('destino', 150);
            $table->text('contenido')->nullable();
            $table->enum('estado', ['PENDIENTE', 'ENVIADA', 'ENTREGADA', 'LEIDA', 'FALLIDA'])->default('PENDIENTE');
            $table->string('proveedor_id', 100)->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('enviada_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacion');
        Schema::dropIfExists('plantilla_notificacion');
    }
};
