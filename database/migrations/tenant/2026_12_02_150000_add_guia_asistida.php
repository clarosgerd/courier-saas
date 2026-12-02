<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MSG-13 Guía asistida: el recojo pedido por WhatsApp o teléfono lleva el chip "Guía asistida"; la
 * guía que llena el mensajero guarda la firma de conformidad del remitente y por dónde recibe el aviso
 * (WhatsApp o SMS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('solicitud_recojo', fn (Blueprint $table) => $table->boolean('guia_asistida')->default(false));
        Schema::table('guia', function (Blueprint $table) {
            $table->boolean('asistida')->default(false);
            $table->string('aviso_remitente', 8)->nullable();
            $table->string('firma_conformidad_url', 300)->nullable();
            $table->timestampTz('conformidad_en')->nullable();
        });
        DB::statement("ALTER TABLE guia ADD CONSTRAINT guia_aviso_remitente_check CHECK (aviso_remitente IS NULL OR aviso_remitente IN ('WHATSAPP', 'SMS'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE guia DROP CONSTRAINT IF EXISTS guia_aviso_remitente_check');
        Schema::table('guia', fn (Blueprint $table) => $table->dropColumn(['asistida', 'aviso_remitente', 'firma_conformidad_url', 'conformidad_en']));
        Schema::table('solicitud_recojo', fn (Blueprint $table) => $table->dropColumn('guia_asistida'));
    }
};
