<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-06 Flota F2 (modelo v5, sección 15 "Flota: inspección diaria y mantenimiento"):
 *
 * - `inspeccion_vehiculo`: checklist del inicio de jornada (MSG-02): ítems Sí/No, apto, fallas,
 *   foto si algo está mal.
 * - `mantenimiento_vehiculo`: preventivo / correctivo con km, costo, taller y el próximo (por km
 *   y/o fecha).
 * - `documento_vehiculo`: SOAT, inspección técnica, seguro, etc. con vencimiento (el modelo v5 los
 *   anotaba como mantenimiento tipo DOCUMENTO; acá van aparte para poder alertar por vencimiento).
 * - Permiso nuevo `jornada.km` (iniciar/terminar jornada con km e inspección) para el mensajero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inspeccion_vehiculo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jornada_id')->nullable()->constrained('jornada')->nullOnDelete();
            $table->foreignId('vehiculo_id')->constrained('vehiculo');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('checklist'); // {"luces": true, "frenos": true, "llantas": false, ...}
            $table->boolean('apto');
            $table->text('observaciones')->nullable();
            $table->string('foto_path')->nullable();
            $table->timestampTz('realizada_en');

            $table->index(['vehiculo_id', 'realizada_en']);
        });

        Schema::create('mantenimiento_vehiculo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehiculo_id')->constrained('vehiculo');
            $table->enum('tipo', ['PREVENTIVO', 'CORRECTIVO']);
            $table->text('descripcion');
            $table->date('fecha');
            $table->integer('km')->nullable();
            $table->decimal('costo', 12, 2)->nullable();
            $table->string('taller', 120)->nullable();
            $table->integer('proximo_km')->nullable();
            $table->date('proxima_fecha')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vehiculo_id', 'fecha']);
        });
        DB::statement('ALTER TABLE mantenimiento_vehiculo ADD CONSTRAINT mantenimiento_costo_check CHECK (costo IS NULL OR costo >= 0)');
        DB::statement('ALTER TABLE mantenimiento_vehiculo ADD CONSTRAINT mantenimiento_proximo_km_check CHECK (proximo_km IS NULL OR km IS NULL OR proximo_km > km)');

        Schema::create('documento_vehiculo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehiculo_id')->constrained('vehiculo');
            $table->enum('tipo', ['SOAT', 'INSPECCION_TECNICA', 'SEGURO', 'RUAT', 'PERMISO_CIRCULACION', 'OTRO']);
            $table->string('numero', 60)->nullable();
            $table->date('emitido_en')->nullable();
            $table->date('vence_en');
            $table->string('archivo_path')->nullable();
            $table->text('observaciones')->nullable();
            $table->timestamps();

            $table->index(['vence_en']);
        });

        // Foto del tablero al iniciar y al terminar (MSG-02 / MSG-16).
        Schema::table('jornada', function (Blueprint $table) {
            $table->string('foto_km_inicio_path')->nullable();
            $table->string('foto_km_fin_path')->nullable();
        });

        $mensajero = DB::table('rol')->where('codigo', 'mensajero')->value('id');
        if ($mensajero) {
            DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $mensajero, 'permiso' => 'jornada.km']);
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'jornada.km')->delete();
        Schema::table('jornada', function (Blueprint $table) {
            $table->dropColumn(['foto_km_inicio_path', 'foto_km_fin_path']);
        });
        Schema::dropIfExists('documento_vehiculo');
        Schema::dropIfExists('mantenimiento_vehiculo');
        Schema::dropIfExists('inspeccion_vehiculo');
    }
};
