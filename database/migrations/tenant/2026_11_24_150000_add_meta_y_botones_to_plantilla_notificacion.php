<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-15 Plantillas de WhatsApp y notificaciones.
 *
 * - `estado_meta`: estado de aprobación de la plantilla en Meta (BORRADOR → PENDIENTE → APROBADA o
 *   RECHAZADA). Solo se envían las APROBADAS: Meta rechaza mensajes iniciados por la empresa con una
 *   plantilla no aprobada. Por ahora lo actualiza el admin a mano (sin sincronizar con la API de Meta).
 * - `botones`: hasta 3 (respuesta rápida o URL), como los define Meta.
 * - `notificacion.clics`: clics en botones, para la estadística (los completa el webhook de Meta
 *   cuando se implemente la entrada; hoy queda en 0).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plantilla_notificacion', function (Blueprint $table) {
            $table->string('idioma', 10)->default('es')->after('plantilla_ext');
            $table->jsonb('botones')->nullable()->after('cuerpo');
            $table->enum('estado_meta', ['BORRADOR', 'PENDIENTE', 'APROBADA', 'RECHAZADA'])->default('BORRADOR')->after('botones');
            $table->timestampTz('updated_at')->nullable();
        });

        Schema::table('notificacion', function (Blueprint $table) {
            $table->string('evento', 30)->nullable()->after('plantilla_id');
            $table->integer('clics')->default(0)->after('estado');
            $table->index(['plantilla_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::table('notificacion', function (Blueprint $table) {
            $table->dropIndex(['plantilla_id', 'estado']);
            $table->dropColumn(['evento', 'clics']);
        });
        Schema::table('plantilla_notificacion', function (Blueprint $table) {
            $table->dropColumn(['idioma', 'botones', 'estado_meta', 'updated_at']);
        });
    }
};
