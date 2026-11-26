<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageCLI · CLI-16 Reclamos (y su bandeja en StageADMIN).
 *
 * - `reclamo_documento.tipo` suma ESTADO: cada cambio de estado queda en la línea de tiempo del
 *   reclamo junto a los mensajes y adjuntos. `nombre` y `mime` del archivo adjunto.
 * - `reclamo.cliente_usuario_id`: quién lo presentó desde el portal; `resuelto_por`/`resuelto_en`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE reclamo_documento DROP CONSTRAINT IF EXISTS reclamo_documento_tipo_check');
        DB::statement("ALTER TABLE reclamo_documento ADD CONSTRAINT reclamo_documento_tipo_check CHECK (tipo IN ('FOTO', 'FACTURA', 'DOCUMENTO', 'MENSAJE', 'ESTADO'))");
        Schema::table('reclamo_documento', function (Blueprint $table) {
            $table->string('nombre', 200)->nullable()->after('url');
            $table->string('mime', 100)->nullable()->after('nombre');
            $table->foreignId('user_id')->nullable()->after('autor_tipo')->constrained('users')->nullOnDelete();
        });
        Schema::table('reclamo', function (Blueprint $table) {
            $table->foreignId('cliente_usuario_id')->nullable()->after('cliente_id')->constrained('cliente_usuario')->nullOnDelete();
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resuelto_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reclamo', fn (Blueprint $table) => $table->dropConstrainedForeignId('cliente_usuario_id'));
        Schema::table('reclamo', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resuelto_por');
            $table->dropColumn('resuelto_en');
        });
        Schema::table('reclamo_documento', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['nombre', 'mime']);
        });
        DB::statement('ALTER TABLE reclamo_documento DROP CONSTRAINT IF EXISTS reclamo_documento_tipo_check');
        DB::statement("ALTER TABLE reclamo_documento ADD CONSTRAINT reclamo_documento_tipo_check CHECK (tipo IN ('FOTO', 'FACTURA', 'DOCUMENTO', 'MENSAJE'))");
    }
};
