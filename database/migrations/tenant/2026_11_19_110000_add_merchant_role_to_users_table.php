<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * T62 del plan -- retrofit decidido por el usuario tras el hallazgo de T05: el
 * charter modela un comercio como un `user` con `role=merchant`, no como un
 * modelo aparte. Se agrega al CHECK constraint real (Postgres no usa un tipo
 * ENUM nativo para esto, Laravel lo traduce a un CHECK).
 *
 * De paso, un drift real encontrado tocando esto: el default de la columna en
 * Postgres seguía en 'courier' (el placeholder incorrecto de antes de T16,
 * nunca corregido en la BD aunque el archivo de la migración ya decía
 * 'mensajero' -- editar un default en una migración ya corrida no actualiza
 * las BD donde ya corrió).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users ALTER COLUMN role SET DEFAULT 'mensajero'");
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_role_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('admin', 'operador', 'despachador', 'cajero', 'mensajero', 'merchant'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_role_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('admin', 'operador', 'despachador', 'cajero', 'mensajero'))");
    }
};
