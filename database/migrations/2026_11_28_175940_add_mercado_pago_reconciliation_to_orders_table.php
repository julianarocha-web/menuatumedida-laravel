<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_attempt_started_at')->nullable();
            $table->timestamp('payment_check_after')->nullable();
            $table->timestamp('payment_resolved_at')->nullable();
            $table->timestamp('mp_accredited_at')->nullable();
            $table->index(['payment_resolved_at', 'payment_check_after']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_resolved_at', 'payment_check_after']);
            $table->dropColumn(['payment_attempt_started_at', 'payment_check_after', 'payment_resolved_at', 'mp_accredited_at']);
        });
    }
};
