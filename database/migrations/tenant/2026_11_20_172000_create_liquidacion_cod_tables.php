<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 7 -- `liquidacion_cod`+`liquidacion_cod_guia` (sección 13 del .sql):
 * liquidación al REMITENTE de lo cobrado contra entrega (empresa -> cliente,
 * menos comisión) -- dirección distinta a `Settlement`/T22 (mensajero ->
 * empresa, cierre de caja), no se solapan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('liquidacion_cod', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('cliente');
            $table->date('desde');
            $table->date('hasta');
            $table->decimal('total_cobrado', 12, 2);
            $table->decimal('comision', 12, 2)->default(0);
            $table->enum('estado', ['BORRADOR', 'APROBADA', 'PAGADA'])->default('BORRADOR');
            $table->timestampTz('pagada_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE liquidacion_cod ADD COLUMN neto numeric(12,2) GENERATED ALWAYS AS (total_cobrado - comision) STORED');

        Schema::create('liquidacion_cod_guia', function (Blueprint $table) {
            $table->foreignId('liquidacion_id')->constrained('liquidacion_cod')->cascadeOnDelete();
            $table->foreignUuid('guia_id')->unique()->constrained('guia'); // una guia se liquida una sola vez

            $table->primary(['liquidacion_id', 'guia_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('liquidacion_cod_guia');
        Schema::dropIfExists('liquidacion_cod');
    }
};
