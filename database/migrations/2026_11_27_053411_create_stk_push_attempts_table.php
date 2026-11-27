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
        Schema::create('stk_push_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shortcode_id')->constrained()->restrictOnDelete();
            $table->string('idempotency_key', 100);
            $table->char('request_hash', 64);
            $table->string('phone_number', 15);
            $table->unsignedInteger('amount');
            $table->string('account_reference', 12);
            $table->string('transaction_type', 50);
            $table->string('environment', 20);
            $table->string('status', 20)->default('initiating');
            $table->string('merchant_request_id')->nullable();
            $table->string('checkout_request_id')->nullable();
            $table->json('initiation_response')->nullable();
            $table->timestamps();

            $table->unique(['shortcode_id', 'idempotency_key']);
            $table->index(['shortcode_id', 'checkout_request_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stk_push_attempts');
    }
};
