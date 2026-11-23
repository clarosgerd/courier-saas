<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Planes administrables desde StageBACK ("Alta de empresas, planes, comisiones" -- actores del
 * documento guía). Sin cobro todavía ("el cobro del SaaS se definirá después"): un plan define lo
 * incluido y el precio de referencia, y el uso del mes se mide contra él.
 *
 * - `activo`: un plan con empresas no se borra, se desactiva (deja de ofrecerse).
 * - `publico`: aparece en la landing y en el registro.
 * - `solicitudes_empresa.plan_id`: el plan que eligió quien se registró; el super admin lo
 *   confirma o lo cambia al aprobar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('descripcion', 255)->nullable()->after('name');
            $table->boolean('activo')->default(true)->after('features');
            $table->boolean('publico')->default(true)->after('activo');
            $table->smallInteger('orden')->default(0)->after('publico');
        });

        Schema::table('solicitudes_empresa', function (Blueprint $table) {
            $table->foreignId('plan_id')->nullable()->after('mensaje')->constrained('plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('solicitudes_empresa', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['descripcion', 'activo', 'publico', 'orden']);
        });
    }
};
