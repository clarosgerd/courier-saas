<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T62 del plan: webhooks (charter, Event-Driven) y carga masiva CSV para
 * comercios. `webhook_url` solo tiene sentido para `role=merchant`, pero vive
 * en `users` igual que `phone`/`is_active` -- no hace falta una tabla aparte
 * para un solo campo opcional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('webhook_url')->nullable()->after('is_active');
        });

        Schema::create('bulk_upload_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('users')->cascadeOnDelete();
            $table->string('filename');
            $table->unsignedInteger('total_rows');
            $table->unsignedInteger('success_count');
            $table->jsonb('errors')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_upload_logs');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('webhook_url');
        });
    }
};
