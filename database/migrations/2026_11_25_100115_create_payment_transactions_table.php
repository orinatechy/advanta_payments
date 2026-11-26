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
        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shortcode_id')->constrained()->restrictOnDelete();
            $table->string('TransactionType', 100);
            $table->string('TransID', 50);
            $table->dateTime('TransTime');
            $table->decimal('TransAmount', 18, 2);
            $table->string('BusinessShortCode', 30);
            $table->string('BillRefNumber', 100)->nullable();
            $table->string('InvoiceNumber', 100)->nullable();
            $table->decimal('OrgAccountBalance', 18, 2)->nullable();
            $table->string('ThirdPartyTransID', 100)->nullable();
            $table->string('MSISDN', 255)->nullable();
            $table->string('FirstName', 150)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['shortcode_id', 'TransID'], 'uq_shortcode_transaction');
            $table->index(['shortcode_id', 'TransTime', 'id'], 'idx_shortcode_time');
            $table->index(['TransTime', 'id'], 'idx_transaction_time');
            $table->index('TransID', 'idx_transaction_id');
            $table->index('created_at', 'idx_created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_transactions');
    }
};
