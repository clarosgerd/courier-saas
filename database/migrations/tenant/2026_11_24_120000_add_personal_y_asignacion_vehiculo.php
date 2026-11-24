<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-05 Personal y ADM-06 Flota.
 *
 * Personal = los usuarios de la empresa (no una tabla `personal` aparte como en el modelo v5):
 * jornadas, rutas, tareas, arqueos y calificaciones ya cuelgan de `users`, y una segunda identidad
 * habría que mantenerla sincronizada. Se agregan los datos laborales del modelo v5:
 * documento, código interno y estado (ACTIVO, VACACION, BAJA, SUSPENDIDO -- distinto de
 * `is_active`, que es solo el acceso al sistema).
 *
 * `vehiculo_asignacion` (modelo v5): qué mensajero usa qué vehículo y desde cuándo, con historial.
 * "Un mensajero solo puede tener un vehículo asignado a la vez" lo garantiza la base.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('tipo_documento', 5)->nullable()->after('phone');
            $table->foreign('tipo_documento')->references('codigo')->on('tipo_documento');
            $table->string('nro_documento', 20)->nullable()->after('tipo_documento');
            $table->string('codigo_interno', 20)->nullable()->unique()->after('nro_documento');
            $table->enum('estado_personal', ['ACTIVO', 'VACACION', 'BAJA', 'SUSPENDIDO'])->default('ACTIVO')->after('is_active');
        });

        Schema::create('vehiculo_asignacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehiculo_id')->constrained('vehiculo')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->date('desde');
            $table->date('hasta')->nullable();
            $table->foreignId('asignado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['vehiculo_id', 'desde']);
        });
        DB::statement('ALTER TABLE vehiculo_asignacion ADD CONSTRAINT vehiculo_asignacion_fechas_check CHECK (hasta IS NULL OR hasta >= desde)');
        DB::statement(<<<'SQL'
            ALTER TABLE vehiculo_asignacion ADD CONSTRAINT vehiculo_asignacion_un_vehiculo_por_mensajero
            EXCLUDE USING gist (user_id WITH =, daterange(desde, coalesce(hasta, 'infinity'::date), '[]') WITH &&)
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('vehiculo_asignacion');
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['tipo_documento']);
            $table->dropUnique(['codigo_interno']);
            $table->dropColumn(['tipo_documento', 'nro_documento', 'codigo_interno', 'estado_personal']);
        });
    }
};
