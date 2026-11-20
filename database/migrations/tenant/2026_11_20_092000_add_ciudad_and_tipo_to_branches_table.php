<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1 (cont.) -- `branches` ya es el equivalente de `sucursal` del .sql
 * (T05); se le agregan los 2 campos que le faltan: `tipo` y `ciudad_id`. No
 * se toca ni se borra `city` (texto libre) para no romper lo que ya lee esa
 * columna (Shipment::$fillable, reportes, etc.); `ciudad_id` queda como el
 * campo real y `city` como snapshot de texto, mismo patrón ya usado en
 * `shipments.origin_city`/`origin_point`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->enum('tipo', ['OFICINA', 'HUB', 'ALMACEN', 'AEROPUERTO', 'AGENCIA'])->default('OFICINA')->after('name');
            $table->foreignId('ciudad_id')->nullable()->after('city')->constrained('ciudad')->nullOnDelete();
        });

        // Backfill best-effort: empareja branches.city con ciudad.nombre si hay match exacto.
        DB::statement(<<<'SQL'
            UPDATE branches SET ciudad_id = ciudad.id
            FROM ciudad WHERE lower(branches.city) = lower(ciudad.nombre) AND branches.ciudad_id IS NULL
        SQL);
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ciudad_id');
            $table->dropColumn('tipo');
        });
    }
};
