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
        Schema::table('shortcodes', function (Blueprint $table): void {
            $table->text('consumer_key')->nullable();
            $table->text('consumer_secret')->nullable();
            $table->text('passkey')->nullable();
            $table->string('transaction_type', 50)->nullable();
            $table->string('party_b', 30)->nullable();
            $table->string('mpesa_environment', 20)->default('production');
            $table->boolean('stk_push_enabled')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shortcodes', function (Blueprint $table): void {
            $table->dropColumn([
                'consumer_key',
                'consumer_secret',
                'passkey',
                'transaction_type',
                'party_b',
                'mpesa_environment',
                'stk_push_enabled',
            ]);
        });
    }
};
