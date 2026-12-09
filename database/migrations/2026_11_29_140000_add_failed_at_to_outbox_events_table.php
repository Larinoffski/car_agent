<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The terminal marker of an event that failed outbox.max_attempts times: parked, no longer scanned by the relay,
        // re-armed only by `outbox:retry-failed`. Existing rows get null, so they stay due as before.
        Schema::table('outbox_events', function (Blueprint $table) {
            $table->timestampTz('failed_at')->nullable();
        });

        // The due scan skips parked rows; the index must not hold them either.
        DB::statement('DROP INDEX IF EXISTS outbox_events_due_idx');
        DB::statement('CREATE INDEX outbox_events_due_idx ON outbox_events (next_attempt_at, id) WHERE published_at IS NULL AND failed_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS outbox_events_due_idx');
        Schema::table('outbox_events', function (Blueprint $table) {
            $table->dropColumn('failed_at');
        });
        DB::statement('CREATE INDEX outbox_events_due_idx ON outbox_events (next_attempt_at, id) WHERE published_at IS NULL');
    }
};
