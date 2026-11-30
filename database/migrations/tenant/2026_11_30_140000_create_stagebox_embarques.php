<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageBOX · bloque 3: embarques internacionales (Miami → Bolivia).
 *
 * Un embarque agrupa paquetes del warehouse (modalidad equipaje, carga aérea o marítimo, con su
 * agencia despachante y la guía del transporte) y avanza Abierto → Salió de Miami → En aduana →
 * Liberado → Recibido en Bolivia. Sus documentos (guía aérea o BL, DUI, otros) se suben como
 * archivos; las facturas de compra salen de las prealertas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('box_embarque', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->foreignId('sucursal_origen_id')->constrained('branches');
            /** Donde llega a Bolivia (pasa aduana ahí). */
            $table->foreignId('sucursal_destino_id')->constrained('branches');
            $table->enum('modalidad', ['AEREO', 'MARITIMO', 'EQUIPAJE']);
            $table->string('agencia_despachante', 150)->nullable();
            /** Número de la guía aérea, BL o ticket del equipaje. */
            $table->string('guia_transporte', 60)->nullable();
            $table->enum('estado', ['ABIERTO', 'SALIO', 'EN_ADUANA', 'LIBERADO', 'RECIBIDO'])->default('ABIERTO');
            $table->timestampTz('salio_en')->nullable();
            $table->timestampTz('aduana_en')->nullable();
            $table->timestampTz('liberado_en')->nullable();
            $table->timestampTz('recibido_en')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('box_embarque_documento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('embarque_id')->constrained('box_embarque')->cascadeOnDelete();
            $table->enum('tipo', ['GUIA_TRANSPORTE', 'DUI', 'OTRO']);
            $table->string('nombre', 150);
            $table->string('archivo');
            $table->foreignId('subido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::table('box_paquete', fn (Blueprint $table) => $table->foreignId('embarque_id')->nullable()->constrained('box_embarque')->nullOnDelete());

        $id = DB::table('rol')->where('codigo', 'operador_box')->value('id');
        if ($id) {
            DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => 'box.embarcar']);
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'box.embarcar')->delete();
        Schema::table('box_paquete', fn (Blueprint $table) => $table->dropConstrainedForeignId('embarque_id'));
        Schema::dropIfExists('box_embarque_documento');
        Schema::dropIfExists('box_embarque');
    }
};
