<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T45 del plan: "sincroniza con peticiones idempotentes (Idempotency-Key) al
 * recuperar conectividad 4G" (charter, 2.2). Guarda la respuesta real ya dada
 * para no repetir el efecto si el mismo request llega dos veces (típico de
 * una app offline-first reintentando un POST que SÍ llegó pero cuya respuesta
 * se perdió por la conexión). `fingerprint` detecta mal uso: la misma key con
 * datos distintos es un error del cliente, no una repetición legítima.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('fingerprint', 64);
            $table->unsignedSmallInteger('status_code');
            $table->text('response_body')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
