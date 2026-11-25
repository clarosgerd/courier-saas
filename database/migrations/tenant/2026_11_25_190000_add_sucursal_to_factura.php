<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADM-13 · Facturación por sucursal: cada factura individual queda en la sucursal donde se cobró
 * (mostrador al admitir, ventanilla al entregar). Las agrupadas del corte mensual de cuentas
 * corrientes son de la empresa (NULL). Sirve para filtrar y para los roles por sucursal.
 *
 * Datos viejos: la sucursal del cobro del flete de esa guía hecho cuando se creó la factura (el
 * más cercano en el tiempo), y si no hay cobro, la de origen de la guía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factura', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('cliente_id')->constrained('branches')->nullOnDelete();
            $table->index(['sucursal_id', 'created_at']);
        });

        $this->rellenar();
    }

    /** Facturas individuales sin sucursal: la del cobro del flete, o la de origen de la guía. */
    public function rellenar(): void
    {
        DB::statement("
            UPDATE factura f SET sucursal_id = coalesce(
                (SELECT p.sucursal_id FROM pago p JOIN factura_guia fg ON fg.guia_id = p.guia_id
                 WHERE fg.factura_id = f.id AND p.concepto = 'FLETE' AND p.sucursal_id IS NOT NULL
                 ORDER BY abs(extract(epoch FROM (p.pagado_en - f.created_at))) LIMIT 1),
                (SELECT g.sucursal_origen_id FROM guia g JOIN factura_guia fg ON fg.guia_id = g.id WHERE fg.factura_id = f.id LIMIT 1))
            WHERE f.tipo = 'INDIVIDUAL' AND f.sucursal_id IS NULL
        ");
    }

    public function down(): void
    {
        Schema::table('factura', function (Blueprint $table) {
            $table->dropIndex(['sucursal_id', 'created_at']);
            $table->dropConstrainedForeignId('sucursal_id');
        });
    }
};
