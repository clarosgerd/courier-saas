<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre de caja del mostrador: cada cobro queda atado al arqueo que lo rindió. Antes la caja se
 * calculaba por hora ("cobros desde el último cierre") y un cobro del mismo segundo que el cierre
 * quedaba dentro y fuera a la vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pago', function (Blueprint $table) {
            $table->foreignId('arqueo_id')->nullable()->after('jornada_id')->constrained('arqueo')->nullOnDelete();
            $table->index(['cobrado_por', 'arqueo_id']);
        });
    }

    public function down(): void
    {
        Schema::table('pago', function (Blueprint $table) {
            $table->dropIndex(['cobrado_por', 'arqueo_id']);
            $table->dropConstrainedForeignId('arqueo_id');
        });
    }
};
