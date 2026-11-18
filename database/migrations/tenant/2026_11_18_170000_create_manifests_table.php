<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T19 del plan: manifiestos interdepartamentales y bodega. Un manifiesto agrupa
 * N guias que viajan juntas entre 2 ciudades/departamentos (mismo camion/bus) --
 * 'open' = en bodega, acumulando guias; 'in_transit' = ya salio; 'delivered' =
 * llego a la bodega de destino (NO significa que cada guia ya se entrego al
 * destinatario final, eso es despacho local, fuera de este alcance).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manifests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('origin_city', 100);
            $table->string('destination_city', 100);
            $table->string('origin_department', 50);
            $table->string('destination_department', 50);
            $table->enum('status', ['open', 'in_transit', 'delivered'])->default('open');
            $table->foreignId('courier_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->foreignId('manifest_id')->nullable()->after('settlement_id')->constrained('manifests')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manifest_id');
        });

        Schema::dropIfExists('manifests');
    }
};
