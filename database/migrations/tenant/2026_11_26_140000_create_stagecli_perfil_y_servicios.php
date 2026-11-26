<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageCLI · CLI-18 Perfil y "Alta de servicio" (mockup).
 *
 * - `otp_codigo.proposito` suma CELULAR: verificar el celular nuevo al cambiarlo desde el perfil.
 * - `cliente.preferencias_notificacion`: la matriz evento × canal de los avisos al remitente
 *   (`{"ENTREGADO": ["WHATSAPP", "EMAIL"], ...}`); null = las de por defecto.
 * - `servicio.requiere_habilitacion` + `servicio.habilitacion`: servicios que el cliente tiene que
 *   pedir (ej. contra entrega, carga) y si se habilitan solos (AUTOMATICA) o los revisa la empresa
 *   (MANUAL). `cliente_servicio`: cada pedido de alta (SOL-SRV-00001) y su estado.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE otp_codigo DROP CONSTRAINT IF EXISTS otp_codigo_proposito_check');
        DB::statement("ALTER TABLE otp_codigo ADD CONSTRAINT otp_codigo_proposito_check CHECK (proposito IN ('INGRESO', 'REGISTRO', 'CELULAR'))");

        Schema::table('cliente', function (Blueprint $table) {
            $table->jsonb('preferencias_notificacion')->nullable();
        });

        Schema::table('servicio', function (Blueprint $table) {
            $table->boolean('requiere_habilitacion')->default(false)->after('visible_cliente');
            $table->enum('habilitacion', ['AUTOMATICA', 'MANUAL'])->default('MANUAL')->after('requiere_habilitacion');
        });

        Schema::create('cliente_servicio', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->nullable()->unique();
            $table->foreignId('cliente_id')->constrained('cliente')->cascadeOnDelete();
            $table->foreignId('servicio_id')->constrained('servicio');
            $table->enum('estado', ['PENDIENTE', 'ACTIVO', 'RECHAZADO', 'SUSPENDIDO'])->default('PENDIENTE');
            $table->foreignId('ciudad_origen_id')->nullable()->constrained('ciudad')->nullOnDelete();
            $table->string('destinos', 300)->nullable();
            $table->text('descripcion')->nullable();
            $table->foreignId('solicitado_por')->nullable()->constrained('cliente_usuario')->nullOnDelete();
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resuelto_en')->nullable();
            $table->text('motivo_rechazo')->nullable();
            $table->timestampsTz();

            $table->index(['estado', 'created_at']);
        });
        // Un solo pedido vivo (pendiente o activo) por cliente y servicio.
        DB::statement("CREATE UNIQUE INDEX cliente_servicio_vigente_unique ON cliente_servicio (cliente_id, servicio_id) WHERE estado IN ('PENDIENTE', 'ACTIVO')");
    }

    public function down(): void
    {
        Schema::dropIfExists('cliente_servicio');
        Schema::table('servicio', fn (Blueprint $table) => $table->dropColumn(['requiere_habilitacion', 'habilitacion']));
        Schema::table('cliente', fn (Blueprint $table) => $table->dropColumn('preferencias_notificacion'));
        DB::statement('ALTER TABLE otp_codigo DROP CONSTRAINT IF EXISTS otp_codigo_proposito_check');
        DB::statement("ALTER TABLE otp_codigo ADD CONSTRAINT otp_codigo_proposito_check CHECK (proposito IN ('INGRESO', 'REGISTRO'))");
    }
};
