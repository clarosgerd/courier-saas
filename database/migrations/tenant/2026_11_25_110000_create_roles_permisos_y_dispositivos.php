<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-04 -- matriz de permisos por rol y dispositivos de mensajeros (modelo v5:
 * `rol`, `rol_permiso`, `dispositivo`).
 *
 * - `rol`: los de sistema (admin, operador, despachador, cajero, mensajero, merchant) + los que
 *   arme la empresa. `users.role` guarda el código del rol (un rol por usuario, como hasta ahora):
 *   el CHECK de lista fija se cambia por una FK a `rol.codigo`.
 * - `rol_permiso`: códigos de `CatalogoPermisos` (el catálogo vive en el código: cada permiso
 *   cubre rutas de la API). Los de sistema nacen con el acceso que tenían los `role:` fijos.
 * - `dispositivo`: celular de un mensajero; PENDIENTE hasta que lo aprueba un supervisor,
 *   ACTIVO o REVOCADO. `ultima_sincronizacion_en` alimenta la excepción SIN_SINCRONIZAR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rol', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->string('nombre', 80);
            $table->string('descripcion', 255)->nullable();
            $table->boolean('es_sistema')->default(false);
            $table->timestamps();
        });

        Schema::create('rol_permiso', function (Blueprint $table) {
            $table->foreignId('rol_id')->constrained('rol')->cascadeOnDelete();
            $table->string('permiso', 60);
            $table->primary(['rol_id', 'permiso']);
        });

        Schema::create('dispositivo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('identificador', 100)->unique();
            $table->string('modelo', 80)->nullable();
            $table->string('plataforma', 20)->nullable();
            $table->string('version_app', 20)->nullable();
            $table->text('token_push')->nullable();
            $table->enum('estado', ['PENDIENTE', 'ACTIVO', 'REVOCADO'])->default('PENDIENTE');
            $table->timestampTz('registrado_en');
            $table->foreignId('aprobado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('aprobado_en')->nullable();
            $table->foreignId('revocado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revocado_en')->nullable();
            $table->string('motivo_revocacion', 255)->nullable();
            $table->timestampTz('ultima_sincronizacion_en')->nullable();

            $table->index(['user_id', 'estado']);
        });

        Schema::table('excepcion', function (Blueprint $table) {
            $table->foreignId('dispositivo_id')->nullable()->after('sucursal_id')->constrained('dispositivo')->nullOnDelete();
        });

        $ahora = now();
        foreach (CatalogoPermisos::ROLES_SISTEMA as $codigo => [$nombre, $descripcion]) {
            $id = DB::table('rol')->insertGetId([
                'codigo' => $codigo, 'nombre' => $nombre, 'descripcion' => $descripcion, 'es_sistema' => true,
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $permisos = $codigo === 'admin' ? CatalogoPermisos::deAdmin() : (CatalogoPermisos::PREDETERMINADOS[$codigo] ?? []);
            DB::table('rol_permiso')->insert(array_map(fn ($p) => ['rol_id' => $id, 'permiso' => $p], $permisos));
        }

        // `users.role` deja de ser una lista fija (CHECK) y pasa a apuntar a un rol existente.
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_role_foreign FOREIGN KEY (role) REFERENCES rol (codigo) ON UPDATE CASCADE');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_foreign');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('admin', 'operador', 'despachador', 'cajero', 'mensajero', 'merchant'))");
        Schema::table('excepcion', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dispositivo_id');
        });
        Schema::dropIfExists('dispositivo');
        Schema::dropIfExists('rol_permiso');
        Schema::dropIfExists('rol');
    }
};
