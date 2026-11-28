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
            $table->uuid('payment_attempt_key')->nullable()->unique();
            $table->json('payment_attempt_payload')->nullable();
            $table->text('mp_checkout_url')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['payment_attempt_key']);
            $table->dropColumn(['payment_attempt_key', 'payment_attempt_payload', 'mp_checkout_url']);
        });
    }
};
