<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Autogestión del destinatario completa (DST-02 a DST-08):
 *
 * - `enlace_destinatario.verificado_hasta`: el destinatario confirmó con el código de WhatsApp (y, si
 *   el envío es asegurado, con los 3 últimos dígitos de su CI) y puede pedir cambios de lugar o de
 *   persona autorizada hasta esa hora.
 * - `otp_codigo.proposito` suma DESTINATARIO (el mismo mecanismo de códigos de StageCLI; se conservan INGRESO, REGISTRO y CELULAR).
 * - `cobro_qr`: el recargo de un cambio de lugar se paga por QR (concepto CAMBIO). Lo paga el
 *   destinatario, que no es cliente: `cliente_id` pasa a ser opcional y el QR queda atado a la
 *   solicitud de cambio. El pago lleva concepto CAMBIO_ENTREGA (no FLETE: no descuenta del flete por
 *   cobrar de la guía).
 * - `solicitud_cambio_entrega.autorizado_celular` (DST-06, opcional).
 * - `calificacion.etiquetas` (chips de DST-08) y una sola calificación del destinatario por guía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enlace_destinatario', fn (Blueprint $t) => $t->timestampTz('verificado_hasta')->nullable());

        DB::statement('ALTER TABLE otp_codigo DROP CONSTRAINT IF EXISTS otp_codigo_proposito_check');
        DB::statement("ALTER TABLE otp_codigo ADD CONSTRAINT otp_codigo_proposito_check CHECK (proposito IN ('INGRESO', 'REGISTRO', 'CELULAR', 'DESTINATARIO'))");

        DB::statement('ALTER TABLE cobro_qr ALTER COLUMN cliente_id DROP NOT NULL');
        DB::statement('ALTER TABLE cobro_qr DROP CONSTRAINT IF EXISTS cobro_qr_concepto_check');
        DB::statement("ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_concepto_check CHECK (concepto IN ('GUIA', 'SALDO', 'COD', 'CARGA', 'CAMBIO'))");
        Schema::table('cobro_qr', fn (Blueprint $t) => $t->foreignId('solicitud_cambio_id')->nullable()->constrained('solicitud_cambio_entrega')->nullOnDelete());
        DB::statement("ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_cliente_check CHECK (cliente_id IS NOT NULL OR concepto = 'CAMBIO')");
        DB::statement("ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_cambio_check CHECK (concepto <> 'CAMBIO' OR solicitud_cambio_id IS NOT NULL)");

        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_concepto_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_concepto_check CHECK (concepto IN ('FLETE', 'COD', 'ABONO_CC', 'ALMACENAJE', 'VENTA_CUPON', 'DEVOLUCION', 'CAMBIO_ENTREGA'))");

        Schema::table('solicitud_cambio_entrega', fn (Blueprint $t) => $t->string('autorizado_celular', 20)->nullable());

        Schema::table('calificacion', fn (Blueprint $t) => $t->jsonb('etiquetas')->nullable());
        DB::statement("CREATE UNIQUE INDEX calificacion_destinatario_unica ON calificacion (guia_id) WHERE origen = 'DESTINATARIO'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS calificacion_destinatario_unica');
        Schema::table('calificacion', fn (Blueprint $t) => $t->dropColumn('etiquetas'));
        Schema::table('solicitud_cambio_entrega', fn (Blueprint $t) => $t->dropColumn('autorizado_celular'));

        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_concepto_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_concepto_check CHECK (concepto IN ('FLETE', 'COD', 'ABONO_CC', 'ALMACENAJE', 'VENTA_CUPON', 'DEVOLUCION')) NOT VALID");

        DB::table('cobro_qr')->where('concepto', 'CAMBIO')->delete();
        DB::statement('ALTER TABLE cobro_qr DROP CONSTRAINT IF EXISTS cobro_qr_cambio_check');
        DB::statement('ALTER TABLE cobro_qr DROP CONSTRAINT IF EXISTS cobro_qr_cliente_check');
        Schema::table('cobro_qr', fn (Blueprint $t) => $t->dropConstrainedForeignId('solicitud_cambio_id'));
        DB::statement('ALTER TABLE cobro_qr DROP CONSTRAINT IF EXISTS cobro_qr_concepto_check');
        DB::statement("ALTER TABLE cobro_qr ADD CONSTRAINT cobro_qr_concepto_check CHECK (concepto IN ('GUIA', 'SALDO', 'COD', 'CARGA'))");
        DB::statement('ALTER TABLE cobro_qr ALTER COLUMN cliente_id SET NOT NULL');

        DB::table('otp_codigo')->where('proposito', 'DESTINATARIO')->delete();
        DB::statement('ALTER TABLE otp_codigo DROP CONSTRAINT IF EXISTS otp_codigo_proposito_check');
        DB::statement("ALTER TABLE otp_codigo ADD CONSTRAINT otp_codigo_proposito_check CHECK (proposito IN ('INGRESO', 'REGISTRO', 'CELULAR'))");

        Schema::table('enlace_destinatario', fn (Blueprint $t) => $t->dropColumn('verificado_hasta'));
    }
};
