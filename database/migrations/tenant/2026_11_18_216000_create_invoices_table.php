<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T05 del plan -- sección 5.2 del charter. Solo esquema: T25 (facturación
 * electrónica SIN) sigue bloqueado por falta de credenciales de sandbox
 * reales, nada escribe en esta tabla todavía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('settlement_id')->nullable()->constrained()->nullOnDelete();
            $table->string('cuf')->nullable();
            $table->string('invoice_number')->nullable();
            $table->string('nit_ci', 20);
            $table->decimal('amount', 10, 2);
            $table->string('xml_url')->nullable();
            $table->string('pdf_url')->nullable();
            $table->string('sin_status', 20)->default('pending');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
