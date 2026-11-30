<?php

use App\Support\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Interlínea courier → aerolínea (las dos en STAGE-CARGO, cada una con su base).
 *
 * Del lado de la aerolínea: `convenio_interlinea` (el courier lo pide, la aerolínea lo aprueba y lo
 * ata a su cliente corporativo a crédito y a un servicio aéreo) e `interlinea_envio` (la AWB que se
 * generó sola desde un despacho del courier, con sus sacas y la entrega al mensajero del courier).
 * Del lado del courier: el despacho guarda la AWB de la aerolínea. Las referencias a la otra empresa
 * van sin FK (otra base).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('convenio_interlinea', function (Blueprint $table) {
            $table->id();
            $table->string('courier_tenant_id')->unique();
            $table->string('courier_nombre', 150);
            $table->string('courier_nit', 20)->nullable();
            $table->string('courier_telefono', 20)->nullable();
            $table->enum('estado', ['SOLICITADO', 'APROBADO', 'RECHAZADO', 'SUSPENDIDO'])->default('SOLICITADO');
            $table->foreignId('cliente_id')->nullable()->constrained('cliente')->nullOnDelete();
            $table->foreignId('servicio_id')->nullable()->constrained('servicio')->nullOnDelete();
            $table->timestampTz('solicitado_en')->useCurrent();
            $table->timestampTz('resuelto_en')->nullable();
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('observaciones')->nullable();
        });

        Schema::create('interlinea_envio', function (Blueprint $table) {
            $table->id();
            $table->foreignId('convenio_id')->constrained('convenio_interlinea');
            $table->string('courier_tenant_id');
            $table->unsignedBigInteger('despacho_id');
            $table->unsignedBigInteger('despacho_numero');
            $table->foreignUuid('guia_id')->unique()->constrained('guia');
            /** Sacas y piezas sueltas del despacho: codigo, tipo, peso y las piezas del courier que llevan. */
            $table->jsonb('items');
            $table->enum('estado', ['PENDIENTE', 'ENTREGADA'])->default('PENDIENTE');
            $table->string('entregado_a', 150)->nullable();
            $table->string('entregado_doc', 20)->nullable();
            $table->string('firma_url')->nullable();
            $table->timestampTz('entregado_en')->nullable();
            $table->foreignId('entregado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['courier_tenant_id', 'despacho_id']);
        });

        Schema::table('despacho', function (Blueprint $table) {
            $table->string('interlinea_awb', 20)->nullable();
            $table->uuid('interlinea_guia_id')->nullable();
        });

        $id = DB::table('rol')->where('codigo', 'agente_aereo')->value('id');
        if ($id && CatalogoPermisos::existe('aire.interlinea')) {
            DB::table('rol_permiso')->insertOrIgnore(['rol_id' => $id, 'permiso' => 'aire.interlinea']);
        }
    }

    public function down(): void
    {
        DB::table('rol_permiso')->where('permiso', 'aire.interlinea')->delete();
        Schema::table('despacho', fn (Blueprint $table) => $table->dropColumn(['interlinea_awb', 'interlinea_guia_id']));
        Schema::dropIfExists('interlinea_envio');
        Schema::dropIfExists('convenio_interlinea');
    }
};
