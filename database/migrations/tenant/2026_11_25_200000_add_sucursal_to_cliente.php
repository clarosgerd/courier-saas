<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADM-10/12 · Cuentas corrientes por sucursal: `cliente.sucursal_id` = la sucursal que lo atiende
 * (NULL = de toda la empresa). Su cuenta corriente es de esa sucursal: filtros y roles por sucursal.
 * Se completa sola en el alta del mostrador; desde Clientes se elige.
 *
 * Datos viejos: la sucursal de origen de la mayoría de sus guías (si tiene guías).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cliente', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('tarifario_id')->constrained('branches')->nullOnDelete();
            $table->index('sucursal_id');
        });

        $this->rellenar();
    }

    /** Clientes sin sucursal: la de origen más frecuente de sus guías (desempate: la más reciente). */
    public function rellenar(): void
    {
        DB::statement('
            UPDATE cliente c SET sucursal_id = (
                SELECT g.sucursal_origen_id FROM guia g
                WHERE g.cliente_id = c.id AND g.sucursal_origen_id IS NOT NULL
                GROUP BY g.sucursal_origen_id ORDER BY count(*) DESC, max(g.created_at) DESC LIMIT 1)
            WHERE c.sucursal_id IS NULL
        ');
    }

    public function down(): void
    {
        Schema::table('cliente', function (Blueprint $table) {
            $table->dropIndex(['sucursal_id']);
            $table->dropConstrainedForeignId('sucursal_id');
        });
    }
};
