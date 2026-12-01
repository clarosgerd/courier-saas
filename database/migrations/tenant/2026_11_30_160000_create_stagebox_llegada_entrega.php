<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageBOX · BOX-04 Llegada, cobro y entrega.
 *
 * El paquete suma los estados de Bolivia: LISTO (para retirar en la sucursal del casillero),
 * EN_CAMINO (a su ciudad) y EN_REPARTO (a domicilio), y cuándo se recibió y se entregó. El embarque
 * guarda el cierre de su recepción física (lo no leído queda faltante).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE box_paquete DROP CONSTRAINT IF EXISTS box_paquete_estado_check');
        DB::statement("ALTER TABLE box_paquete ADD CONSTRAINT box_paquete_estado_check CHECK (estado::text = ANY (ARRAY['SIN_IDENTIFICAR','EN_MIAMI','EMBARCADO','EN_ADUANA','LIBERADO','EN_BOLIVIA','EN_CAMINO','LISTO','EN_REPARTO','ENTREGADO','DEVUELTO']::text[]))");
        Schema::table('box_paquete', function (Blueprint $table) {
            $table->timestampTz('recibido_bolivia_en')->nullable();
            $table->foreignId('recibido_bolivia_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('entregado_en')->nullable();
        });
        Schema::table('box_embarque', function (Blueprint $table) {
            $table->timestampTz('recepcion_cerrada_en')->nullable();
            $table->foreignId('recepcion_cerrada_por')->nullable()->constrained('users')->nullOnDelete();
        });

        $id = DB::table('rol')->where('codigo', 'operador_box')->value('id');
        if ($id) {
            DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => 'box.entregar']);
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'box.entregar')->delete();
        Schema::table('box_embarque', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recepcion_cerrada_por');
            $table->dropColumn('recepcion_cerrada_en');
        });
        Schema::table('box_paquete', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recibido_bolivia_por');
            $table->dropColumn(['recibido_bolivia_en', 'entregado_en']);
        });
    }
};
