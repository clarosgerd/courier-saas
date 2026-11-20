<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2b (20/11) -- cortar la API para que escriba en `guia`/`pieza` en vez
 * de `shipments`. Estos campos NO están en STAGE_CARGO_modelo_v5.sql (ese
 * modelo resuelve lo mismo con tablas de fases que todavía no existen aquí) --
 * son el equivalente pragmático de lo que `shipments` ya tenía funcionando,
 * para no perder esa funcionalidad real mientras llegan esas fases:
 * - `courier_id` (mensajero asignado): el .sql lo resuelve con `tarea`/`ruta`/
 *   `personal` (fase 5, Operación de campo). Hasta que eso exista, se asigna
 *   directo en la guía, igual que hacía `shipments.courier_id`.
 * - `manifest_id`/`settlement_id`: igual que `shipments` -- `Manifest` y
 *   `Settlement` ya existen tal cual (T19/T22), solo cambia a qué apuntan.
 * - `external_platform`/`external_order_id`: idempotencia real de los
 *   webhooks de Shopify/WooCommerce (T67), igual razón que en `shipments`.
 * - `label_path`/`label_generated_at`: etiqueta PDF (T21), ahora por pieza
 *   en el `.sql` (`pieza.etiqueta_impresa`) -- se mantienen también a nivel
 *   de guía mientras cada guía siga teniendo una sola pieza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guia', function (Blueprint $table) {
            $table->foreignId('courier_id')->nullable()->after('cliente_usuario_id')->constrained('users')->nullOnDelete();
            $table->foreignId('manifest_id')->nullable()->after('sucursal_retiro_id')->constrained('manifests')->nullOnDelete();
            $table->foreignId('settlement_id')->nullable()->after('manifest_id')->constrained('settlements')->nullOnDelete();
            $table->string('external_platform')->nullable()->after('settlement_id');
            $table->string('external_order_id')->nullable()->after('external_platform');
            $table->string('label_path')->nullable()->after('external_order_id');
            $table->timestampTz('label_generated_at')->nullable()->after('label_path');

            $table->unique(['external_platform', 'external_order_id']);
        });
    }

    public function down(): void
    {
        Schema::table('guia', function (Blueprint $table) {
            $table->dropUnique(['external_platform', 'external_order_id']);
            $table->dropConstrainedForeignId('courier_id');
            $table->dropConstrainedForeignId('manifest_id');
            $table->dropConstrainedForeignId('settlement_id');
            $table->dropColumn(['external_platform', 'external_order_id', 'label_path', 'label_generated_at']);
        });
    }
};
