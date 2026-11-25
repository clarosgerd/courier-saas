<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-04 — roles por sucursal (modelo v5: `usuario_rol.sucursal_id`, NULL = todas). Un
 * rol ADICIONAL puede valer solo en una sucursal (ej. cajero solo en La Paz); el mismo rol puede
 * estar en varias sucursales. El rol principal y el admin valen siempre en todas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rol_user', function (Blueprint $table) {
            $table->dropPrimary(['user_id', 'rol_id']);
        });
        Schema::table('rol_user', function (Blueprint $table) {
            $table->id()->first();
            $table->foreignId('sucursal_id')->nullable()->after('rol_id')->constrained('branches')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE rol_user ADD CONSTRAINT rol_user_unico UNIQUE NULLS NOT DISTINCT (user_id, rol_id, sucursal_id)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE rol_user DROP CONSTRAINT IF EXISTS rol_user_unico');
        DB::table('rol_user')->whereNotNull('sucursal_id')->delete();
        Schema::table('rol_user', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_id');
            $table->dropColumn('id');
            $table->primary(['user_id', 'rol_id']);
        });
    }
};
