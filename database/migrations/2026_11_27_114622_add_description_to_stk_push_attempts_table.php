<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stk_push_attempts', function (Blueprint $table): void {
            $table->string('description', 100)->default('Payment');
            $table->index(['created_at', 'id'], 'stk_attempt_created_idx');
            $table->index(['shortcode_id', 'created_at', 'id'], 'stk_attempt_shortcode_created_idx');
            $table->index(['phone_number', 'created_at'], 'stk_attempt_phone_created_idx');
            $table->index(['account_reference', 'created_at'], 'stk_attempt_reference_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('stk_push_attempts', function (Blueprint $table): void {
            $table->dropIndex('stk_attempt_created_idx');
            $table->dropIndex('stk_attempt_shortcode_created_idx');
            $table->dropIndex('stk_attempt_phone_created_idx');
            $table->dropIndex('stk_attempt_reference_created_idx');
            $table->dropColumn('description');
        });
    }
};
