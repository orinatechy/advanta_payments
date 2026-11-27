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
        Schema::create('stk_push_callback_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stk_push_attempt_id')->nullable()
                ->constrained('stk_push_attempts')->nullOnDelete();
            $table->string('checkout_request_id', 100);
            $table->string('merchant_request_id', 100);
            $table->char('callback_hash', 64)->unique();
            $table->string('provider_result_code', 32);
            $table->text('provider_result_description');
            $table->string('mpesa_receipt_number', 64)->nullable();
            $table->decimal('callback_amount', 18, 2)->nullable();
            $table->string('callback_mobile_number', 20)->nullable();
            $table->timestamp('provider_transaction_at')->nullable();
            $table->json('raw_callback');
            $table->string('processing_status', 32)->default('unmatched');
            $table->string('processing_message', 255)->nullable();
            $table->unsignedInteger('duplicate_count')->default(0);
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['checkout_request_id', 'processing_status'], 'stk_cb_checkout_status_idx');
            $table->index(['stk_push_attempt_id', 'processing_status'], 'stk_cb_attempt_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stk_push_callback_receipts');
    }
};
