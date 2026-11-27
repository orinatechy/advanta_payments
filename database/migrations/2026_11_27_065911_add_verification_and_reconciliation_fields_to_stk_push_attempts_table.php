<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('stk_push_attempts', function (Blueprint $table): void {
            $table->string('business_shortcode', 64)->nullable();
            $table->string('party_b', 30)->nullable();
            $table->string('verification_state', 32)->default('pending');
            $table->string('verification_result_code', 32)->nullable();
            $table->text('verification_result_description')->nullable();
            $table->unsignedInteger('verification_attempt_count')->default(0);
            $table->timestamp('verification_last_attempt_at')->nullable();
            $table->timestamp('verification_next_attempt_at')->nullable();
            $table->json('verification_response')->nullable();
            $table->string('reconciliation_state', 32)->default('not_ready');
            $table->timestamp('reconciled_at')->nullable();
            $table->foreignId('payment_transaction_id')->nullable()
                ->constrained('payment_transactions')->restrictOnDelete();
            $table->unique('payment_transaction_id', 'stk_push_attempt_payment_unique');
            $table->index(['verification_state', 'verification_next_attempt_at', 'id'], 'stk_attempt_verify_due_idx');
            $table->index(['reconciliation_state', 'id'], 'stk_attempt_reconcile_idx');
        });

        DB::statement(<<<'SQL'
            UPDATE stk_push_attempts AS attempts
            INNER JOIN shortcodes ON shortcodes.id = attempts.shortcode_id
            SET attempts.business_shortcode = shortcodes.shortcode,
                attempts.party_b = COALESCE(NULLIF(shortcodes.party_b, ''), shortcodes.shortcode)
            WHERE attempts.business_shortcode IS NULL
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stk_push_attempts', function (Blueprint $table): void {
            $table->dropUnique('stk_push_attempt_payment_unique');
            $table->dropIndex('stk_attempt_verify_due_idx');
            $table->dropIndex('stk_attempt_reconcile_idx');
            $table->dropConstrainedForeignId('payment_transaction_id');
            $table->dropColumn([
                'business_shortcode',
                'party_b',
                'verification_state',
                'verification_result_code',
                'verification_result_description',
                'verification_attempt_count',
                'verification_last_attempt_at',
                'verification_next_attempt_at',
                'verification_response',
                'reconciliation_state',
                'reconciled_at',
            ]);
        });
    }
};
