<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T17 del plan: el motor de tarifas tenia solo 1 de las 4 estrategias que pide el
 * charter (zona). Esto agrega lo que faltan para volumetrico, interdepartamental y
 * plana-por-comercio -- ver app/Support/Rates/.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rates', function (Blueprint $table) {
            $table->string('type', 20)->default('zone')->after('id');
            $table->string('merchant_code', 50)->nullable()->after('destination_city');
            $table->decimal('price_per_kg', 10, 2)->nullable()->after('price');
            $table->unsignedInteger('volumetric_divisor')->nullable()->after('price_per_kg');
        });

        // origin_city/destination_city/price dejan de ser obligatorios -- una tarifa
        // 'flat' (por comercio) no tiene ruta ni price_per_kg, y 'interdepartamental'/
        // 'volumetric' usan price_per_kg en vez de price.
        DB::statement('ALTER TABLE rates ALTER COLUMN origin_city DROP NOT NULL');
        DB::statement('ALTER TABLE rates ALTER COLUMN destination_city DROP NOT NULL');
        DB::statement('ALTER TABLE rates ALTER COLUMN price DROP NOT NULL');

        Schema::table('rates', function (Blueprint $table) {
            $table->dropUnique(['origin_city', 'destination_city']);
            // Unico por tipo+ruta (zone/interdepartmental) o tipo+comercio (flat) --
            // los NULL de Postgres nunca chocan entre si, asi que esto no restringe
            // volumetric (sin ruta ni merchant_code, pensada como 1 config global).
            $table->unique(['type', 'origin_city', 'destination_city', 'merchant_code'], 'rates_type_route_merchant_unique');
        });

        Schema::table('shipments', function (Blueprint $table) {
            // Peso volumetrico: largo x ancho x alto / divisor (configurable en la
            // tarifa, el estandar del rubro es /5000 en cm).
            $table->decimal('weight_kg', 8, 2)->nullable()->after('shipping_fee');
            $table->decimal('length_cm', 8, 2)->nullable()->after('weight_kg');
            $table->decimal('width_cm', 8, 2)->nullable()->after('length_cm');
            $table->decimal('height_cm', 8, 2)->nullable()->after('width_cm');
            // Identifica al comercio remitente para la tarifa plana negociada. Texto
            // libre por ahora -- todavia no existe un modelo Comercio real (eso es
            // Fase 7/WebAPP, T62/T66), esto deja el engranaje listo para cuando exista.
            $table->string('merchant_code', 50)->nullable()->after('sender_address');
            // Departamento (no ciudad) real de origen/destino -- lo que distingue una
            // ruta interdepartamental de una local no es la ciudad, es el departamento.
            $table->string('origin_department', 50)->nullable()->after('origin_city');
            $table->string('destination_department', 50)->nullable()->after('destination_city');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn([
                'weight_kg', 'length_cm', 'width_cm', 'height_cm',
                'merchant_code', 'origin_department', 'destination_department',
            ]);
        });

        Schema::table('rates', function (Blueprint $table) {
            $table->dropUnique('rates_type_route_merchant_unique');
        });

        DB::statement('ALTER TABLE rates ALTER COLUMN origin_city SET NOT NULL');
        DB::statement('ALTER TABLE rates ALTER COLUMN destination_city SET NOT NULL');

        Schema::table('rates', function (Blueprint $table) {
            $table->unique(['origin_city', 'destination_city']);
            $table->dropColumn(['type', 'merchant_code', 'price_per_kg', 'volumetric_divisor']);
        });
    }
};
