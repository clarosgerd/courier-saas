<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La nota de débito (cobro de más por re-peso) se emite como factura de compra-venta (sector 1): el
 * documento sector 24 del SIN es para devoluciones. Las que se crearon con el 24 todavía no viajaron.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('factura')->where('tipo', 'NOTA_DEBITO')->whereNotIn('estado', ['EMITIDA', 'ANULADA'])->update(['documento_sector' => 1]);
    }

    public function down(): void
    {
        DB::table('factura')->where('tipo', 'NOTA_DEBITO')->whereNotIn('estado', ['EMITIDA', 'ANULADA'])->update(['documento_sector' => 24]);
    }
};
