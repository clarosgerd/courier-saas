<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * StageLOG · LOG-14: el almacenaje de un envío en custodia se cobra al retirarlo en ventanilla, como un
 * pago más (concepto ALMACENAJE) que entra al cierre de caja del mostrador.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_concepto_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_concepto_check CHECK (concepto IN ('FLETE', 'COD', 'ABONO_CC', 'ALMACENAJE'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE pago DROP CONSTRAINT IF EXISTS pago_concepto_check');
        DB::statement("ALTER TABLE pago ADD CONSTRAINT pago_concepto_check CHECK (concepto IN ('FLETE', 'COD', 'ABONO_CC'))");
    }
};
