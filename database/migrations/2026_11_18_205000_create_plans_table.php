<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** T05 del plan -- sección 5.1 del charter. Central: un plan es compartido por todos los tenants que lo usan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('monthly_price', 10, 2);
            $table->unsignedInteger('included_shipments');
            $table->decimal('extra_shipment_price', 10, 2);
            $table->jsonb('features')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};
