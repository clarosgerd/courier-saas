<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageCLI · CLI-01/02 -- ingreso al portal del cliente con código por WhatsApp (sin contraseña).
 *
 * - `otp_codigo`: cada código pedido (ingreso o registro). Se guarda solo el hash; `solicitud` es el
 *   identificador opaco que la app manda al verificar. 3 intentos fallidos bloquean ese celular 15 min.
 *   En un registro, `datos` guarda el formulario hasta que se verifica el celular.
 * - `cliente_usuario`: `usuario` (alias de ingreso de un usuario corporativo, único dentro del NIT),
 *   `email` (correo corporativo, también sirve para ingresar) y `cargo`.
 * - rol de sistema `cliente`: los usuarios del portal (solo el módulo CLI).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_codigo', function (Blueprint $table) {
            $table->id();
            $table->uuid('solicitud')->unique();
            $table->enum('proposito', ['INGRESO', 'REGISTRO']);
            $table->string('celular', 20); // normalizado (591XXXXXXXX)
            $table->foreignId('cliente_usuario_id')->nullable()->constrained('cliente_usuario')->cascadeOnDelete();
            $table->jsonb('datos')->nullable();
            $table->string('codigo_hash');
            $table->smallInteger('intentos')->default(0);
            $table->timestampTz('expira_en');
            $table->timestampTz('bloqueado_hasta')->nullable();
            $table->timestampTz('usado_en')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['celular', 'created_at']);
        });

        Schema::table('cliente_usuario', function (Blueprint $table) {
            $table->string('usuario', 60)->nullable()->after('nombre');
            $table->string('email')->nullable()->after('usuario');
            $table->string('cargo', 80)->nullable()->after('area');
        });
        DB::statement('CREATE UNIQUE INDEX cliente_usuario_usuario_unique ON cliente_usuario (cliente_id, lower(usuario)) WHERE usuario IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX cliente_usuario_email_unique ON cliente_usuario (cliente_id, lower(email)) WHERE email IS NOT NULL');

        // Las empresas nuevas ya lo tienen (la migración de roles crea todos los de ROLES_SISTEMA).
        if (DB::table('rol')->where('codigo', 'cliente')->exists()) {
            return;
        }
        $ahora = now();
        [$nombre, $descripcion] = CatalogoPermisos::ROLES_SISTEMA['cliente'];
        $id = DB::table('rol')->insertGetId([
            'codigo' => 'cliente', 'nombre' => $nombre, 'descripcion' => $descripcion, 'es_sistema' => true,
            'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        DB::table('rol_permiso')->insert(array_map(fn ($p) => ['rol_id' => $id, 'permiso' => $p], CatalogoPermisos::PREDETERMINADOS['cliente']));
    }

    public function down(): void
    {
        DB::table('rol')->where('codigo', 'cliente')->delete();
        DB::statement('DROP INDEX IF EXISTS cliente_usuario_usuario_unique');
        DB::statement('DROP INDEX IF EXISTS cliente_usuario_email_unique');
        Schema::table('cliente_usuario', fn (Blueprint $table) => $table->dropColumn(['usuario', 'email', 'cargo']));
        Schema::dropIfExists('otp_codigo');
    }
};
