<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Emisión real con ERPbo:
 * - `erp_xml`: el XML firmado que devuelve ERPbo (el documento fiscal; el PDF lo arma la plataforma).
 * - `error_tipo`: por qué quedó sin emitir (CONEXION, CONFIGURACION, RECHAZO, INTERNO), en vez de
 *   deducirlo del texto del error: con CONEXION se muestra el aviso de "ERPbo no responde" y el
 *   barrido la reintenta; con CONFIGURACION se reencola al guardar la configuración.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factura', function (Blueprint $table) {
            $table->text('erp_xml')->nullable();
            $table->string('error_tipo', 15)->nullable();
            $table->index(['estado', 'error_tipo']);
        });
        DB::statement("update factura set error_tipo = 'CONEXION' where estado = 'PENDIENTE' and ultimo_error like 'ERPbo no responde%'");
        DB::statement("update factura set error_tipo = 'RECHAZO' where estado = 'RECHAZADA'");
    }

    public function down(): void
    {
        Schema::table('factura', function (Blueprint $table) {
            $table->dropIndex(['estado', 'error_tipo']);
            $table->dropColumn(['erp_xml', 'error_tipo']);
        });
    }
};
