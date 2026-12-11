<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La app del mensajero (NexsolCargo Messenger) reenvía los lotes de GPS que no llegó a confirmar:
 * un punto por usuario y hora. Se borran los duplicados que ya existan y el índice pasa a ser único.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DELETE FROM posicion_mensajero a USING posicion_mensajero b
            WHERE a.user_id = b.user_id AND a.registrado_en = b.registrado_en AND a.id > b.id');

        Schema::table('posicion_mensajero', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'registrado_en']);
            $table->unique(['user_id', 'registrado_en']);
        });
    }

    public function down(): void
    {
        Schema::table('posicion_mensajero', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'registrado_en']);
            $table->index(['user_id', 'registrado_en']);
        });
    }
};
