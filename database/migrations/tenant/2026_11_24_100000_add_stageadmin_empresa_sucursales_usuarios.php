<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN (API) -- ADM-02 Empresa y parámetros, ADM-03 Sucursales y hubs, ADM-04 Usuarios.
 * Sigue el modelo v5 (`parametro`, `sucursal`, `horario_atencion`, `usuario.ultimo_acceso`)
 * adaptado a las tablas que ya existen (`branches`, `users`).
 *
 * - `parametro`: clave/valor JSON de la empresa (operación, alta de clientes, razón social...).
 *   El catálogo de claves válidas y sus defaults vive en `App\Support\ParametrosEmpresa`.
 * - `branches.abreviatura`: nullable en la BD porque el código interno (guías, almacén, tests)
 *   crea sucursales sin ella; la API la exige. Única cuando está.
 * - `branch_user`: sucursales de un usuario; sin filas = todas (igual que `usuario_rol.sucursal_id`
 *   NULL en el modelo v5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parametro', function (Blueprint $table) {
            $table->string('clave', 60)->primary();
            $table->jsonb('valor')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->string('abreviatura', 6)->nullable()->unique()->after('id');
            $table->string('telefono', 20)->nullable()->after('address');
            $table->string('email')->nullable()->after('telefono');
            $table->boolean('activa')->default(true)->after('email');
            $table->boolean('es_hub_transito')->default(false)->after('activa');
        });

        Schema::create('horario_atencion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->smallInteger('dia_semana'); // 1 = lunes ... 7 = domingo
            $table->time('hora_desde');
            $table->time('hora_hasta');
            $table->unique(['branch_id', 'dia_semana', 'hora_desde']);
        });
        DB::statement('ALTER TABLE horario_atencion ADD CONSTRAINT horario_atencion_dia_check CHECK (dia_semana BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE horario_atencion ADD CONSTRAINT horario_atencion_rango_check CHECK (hora_hasta > hora_desde)');

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_login_at')->nullable()->after('is_active');
        });

        Schema::create('branch_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->primary(['user_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_user');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('last_login_at'));
        Schema::dropIfExists('horario_atencion');
        Schema::table('branches', function (Blueprint $table) {
            $table->dropUnique(['abreviatura']);
            $table->dropColumn(['abreviatura', 'telefono', 'email', 'activa', 'es_hub_transito']);
        });
        Schema::dropIfExists('parametro');
    }
};
