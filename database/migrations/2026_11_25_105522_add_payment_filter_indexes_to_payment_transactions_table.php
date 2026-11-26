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
        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->index(['BillRefNumber', 'TransTime', 'id'], 'idx_bill_reference_time');
            $table->index(['TransactionType', 'TransTime', 'id'], 'idx_transaction_type_time');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->dropIndex('idx_bill_reference_time');
            $table->dropIndex('idx_transaction_type_time');
        });
    }
};
