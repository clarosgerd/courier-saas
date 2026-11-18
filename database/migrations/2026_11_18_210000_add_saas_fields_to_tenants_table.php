<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T05 del plan -- sección 5.1 del charter para `tenants`: hasta ahora solo existían
 * las columnas que trae stancl/tenancy por default (`id`, `data` JSON, timestamps).
 * `data` sigue sirviendo para cualquier atributo que no sea una de estas columnas
 * reales (HasDataColumn del paquete lo hace transparente), pero lo que el charter
 * pide consultar/filtrar desde el futuro Admin SaaS (T38: listar por `status`,
 * T40: límites por `plan_id`) necesita columnas reales, no JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('name')->nullable()->after('id');
            $table->string('slug')->nullable()->unique()->after('name');
            $table->string('custom_domain')->nullable()->unique()->after('slug');
            $table->foreignId('plan_id')->nullable()->after('custom_domain')->constrained()->nullOnDelete();
            $table->string('status', 20)->default('trial')->after('plan_id');
            $table->jsonb('branding_config')->nullable()->after('status');
            // Encrypted (cast en App\Models\Tenant) -- credenciales reales de SIN/pasarela
            // QR de cada empresa, nunca en texto plano en la BD.
            $table->text('sin_credentials')->nullable()->after('branding_config');
            $table->text('qr_gateway_config')->nullable()->after('sin_credentials');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn([
                'name', 'slug', 'custom_domain', 'status',
                'branding_config', 'sin_credentials', 'qr_gateway_config',
            ]);
        });
    }
};
