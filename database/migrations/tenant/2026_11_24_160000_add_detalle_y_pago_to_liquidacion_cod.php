<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-14 Liquidaciones COD: rendirle a cada remitente lo cobrado contra entrega,
 * menos la comisión. Se agrega el detalle por guía (monto y comisión de cada una), quién la
 * generó/aprobó/pagó y el comprobante del pago.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liquidacion_cod', function (Blueprint $table) {
            $table->text('observaciones')->nullable()->after('estado');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('aprobada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('aprobada_en')->nullable();
            $table->foreignId('pagada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('medio_pago', 20)->nullable();
            $table->string('comprobante', 100)->nullable();
            $table->text('comprobante_url')->nullable();
        });

        Schema::table('liquidacion_cod_guia', function (Blueprint $table) {
            $table->decimal('importe_cod', 12, 2)->default(0);
            $table->decimal('comision', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('liquidacion_cod_guia', fn (Blueprint $table) => $table->dropColumn(['importe_cod', 'comision']));
        Schema::table('liquidacion_cod', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('aprobada_por');
            $table->dropConstrainedForeignId('pagada_por');
            $table->dropColumn(['observaciones', 'aprobada_en', 'medio_pago', 'comprobante', 'comprobante_url']);
        });
    }
};
