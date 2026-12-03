<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La venta de un cupón prepagado (modo VENTA) es un cobro de caja: concepto VENTA_CUPON (con
 * `pago.cupon_id`), en efectivo o QR, que entra al cierre de caja del mostrador.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_concepto_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_concepto_check CHECK (concepto IN ('FLETE', 'COD', 'ABONO_CC', 'ALMACENAJE', 'VENTA_CUPON'))");
        DB::statement("CREATE UNIQUE INDEX ux_pago_venta_cupon ON pago (cupon_id) WHERE concepto = 'VENTA_CUPON' AND estado = 'CONFIRMADO'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ux_pago_venta_cupon');
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_concepto_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_concepto_check CHECK (concepto IN ('FLETE', 'COD', 'ABONO_CC', 'ALMACENAJE'))");
    }
};
