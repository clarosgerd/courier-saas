<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('courier_id')->constrained('users')->cascadeOnDelete();

            $table->date('period_start');
            $table->date('period_end');

            // Snapshot al momento de liquidar — no se recalcula si cambian shipments despues.
            $table->unsignedInteger('shipments_count')->default(0);
            $table->decimal('total_collected', 10, 2)->default(0);

            $table->enum('status', ['pending', 'reconciled'])->default('pending');
            $table->timestamp('reconciled_at')->nullable();
            $table->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['courier_id', 'status']);
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->foreign('settlement_id')->references('id')->on('settlements')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropForeign(['settlement_id']);
        });

        Schema::dropIfExists('settlements');
    }
};
