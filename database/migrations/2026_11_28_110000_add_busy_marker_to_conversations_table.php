<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set while a turn of the conversation runs (ADR 0057): a random token that only the request that set it
        // knows, and the time after which the mark no longer counts, so that a crashed process cannot lock the
        // conversation for good.
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('busy_token', 64)->nullable()->after('public_id');
            $table->timestamp('busy_until')->nullable()->after('busy_token');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['busy_token', 'busy_until']);
        });
    }
};
