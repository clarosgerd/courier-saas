<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageLOG · LOG-01 Torre de control: posición de los mensajeros.
 *
 * - `posicion_mensajero`: lo que reporta el celular del mensajero (cada 30–60 s, en lotes si estuvo
 *   sin señal). Se depura a los 30 días (`posiciones:depurar`).
 * - `users.ultima_posicion*`: la última, para el mapa sin recorrer el historial; `ultimo_movimiento_en`
 *   marca cuándo se movió por última vez (> 50 m) para saber si está detenido.
 * - Permisos nuevos de StageLOG a los roles de sistema que existen (las empresas nuevas ya nacen con
 *   ellos por `CatalogoPermisos::PREDETERMINADOS`).
 */
return new class extends Migration
{
    private const NUEVOS = [
        'operador' => ['torre.ver', 'chat.central'],
        'despachador' => ['torre.ver', 'chat.central'],
        'mensajero' => ['gps.reportar', 'chat.usar'],
    ];

    public function up(): void
    {
        Schema::create('posicion_mensajero', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('jornada_id')->nullable()->constrained('jornada')->nullOnDelete();
            $table->geography('punto', subtype: 'point', srid: 4326);
            $table->decimal('precision_m', 8, 1)->nullable();
            $table->decimal('velocidad_kmh', 6, 1)->nullable();
            $table->smallInteger('bateria')->nullable();
            $table->timestampTz('registrado_en');
            $table->timestampTz('recibido_en')->useCurrent();

            $table->index(['user_id', 'registrado_en']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->geography('ultima_posicion', subtype: 'point', srid: 4326)->nullable();
            $table->timestampTz('ultima_posicion_en')->nullable();
            $table->timestampTz('ultimo_movimiento_en')->nullable();
            $table->smallInteger('ultima_bateria')->nullable();
        });

        foreach (self::NUEVOS as $rol => $permisos) {
            $id = DB::table('rol')->where('codigo', $rol)->value('id');
            foreach ($id ? $permisos : [] as $p) {
                if (CatalogoPermisos::existe($p)) {
                    DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => $p]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->whereIn('permiso', ['torre.ver', 'chat.central', 'gps.reportar', 'chat.usar'])->delete();
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['ultima_posicion', 'ultima_posicion_en', 'ultimo_movimiento_en', 'ultima_bateria']));
        Schema::dropIfExists('posicion_mensajero');
    }
};
