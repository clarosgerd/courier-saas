<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Saldo a favor del cliente (lo que le quedó a favor en su cuenta corriente, p. ej. al dividir una
 * guía que pagó de más):
 *
 * - medio SALDO_FAVOR: lo usa para pagar el flete de un envío (en el mostrador o en StageCLI); el
 *   pago no se factura de nuevo (ya se facturó cuando pagó de más) y su cuenta corriente lo descuenta.
 * - concepto DEVOLUCION: se le devuelve en efectivo en la caja del mostrador (importe negativo: sale
 *   de la caja).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_medio_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_medio_check CHECK (medio IN ('EFECTIVO', 'QR', 'TRANSFERENCIA', 'TARJETA', 'CUPON', 'SALDO_FAVOR'))");
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_concepto_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_concepto_check CHECK (concepto IN ('FLETE', 'COD', 'ABONO_CC', 'ALMACENAJE', 'VENTA_CUPON', 'DEVOLUCION'))");
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_importe_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_importe_check CHECK ((concepto = 'DEVOLUCION' AND importe < 0) OR (concepto <> 'DEVOLUCION' AND importe > 0))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_importe_check');
        DB::statement('ALTER TABLE pago ADD CONSTRAINT pago_importe_check CHECK (importe > 0)');
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_concepto_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_concepto_check CHECK (concepto IN ('FLETE', 'COD', 'ABONO_CC', 'ALMACENAJE', 'VENTA_CUPON'))");
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_medio_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_medio_check CHECK (medio IN ('EFECTIVO', 'QR', 'TRANSFERENCIA', 'TARJETA', 'CUPON'))");
    }
};
