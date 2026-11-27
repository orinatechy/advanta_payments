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
            $table->string('status', 40)->default('initiating')->change();
        });
        //
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasLongCallbackStatuses = DB::table('stk_push_attempts')->whereRaw('CHAR_LENGTH(status) > 20')->exists();

        if (! $hasLongCallbackStatuses) {
            Schema::table('stk_push_attempts', function (Blueprint $table): void {
                $table->string('status', 20)->default('initiating')->change();
            });
        }
        //
    }
};
