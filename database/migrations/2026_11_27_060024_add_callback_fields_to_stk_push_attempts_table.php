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
        Schema::table('stk_push_attempts', function (Blueprint $table): void {
            $table->string('provider_result_code', 32)->nullable();
            $table->text('provider_result_description')->nullable();
            $table->string('mpesa_receipt_number', 64)->nullable()->index();
            $table->decimal('callback_amount', 18, 2)->nullable();
            $table->string('callback_mobile_number', 20)->nullable();
            $table->timestamp('provider_transaction_at')->nullable();
            $table->timestamp('callback_received_at')->nullable();
            $table->index('checkout_request_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stk_push_attempts', function (Blueprint $table): void {
            $table->dropIndex(['mpesa_receipt_number']);
            $table->dropIndex(['checkout_request_id']);
            $table->dropColumn([
                'provider_result_code',
                'provider_result_description',
                'mpesa_receipt_number',
                'callback_amount',
                'callback_mobile_number',
                'provider_transaction_at',
                'callback_received_at',
            ]);
        });
    }
};
