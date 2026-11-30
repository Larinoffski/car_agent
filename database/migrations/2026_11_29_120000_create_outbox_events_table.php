<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Domain events written in the transaction of the change that caused them, published later by `outbox:relay`
        // (ADR 0068). The payload carries identifiers only, never contact details: the consumer reads what it needs.
        Schema::create('outbox_events', function (Blueprint $table) {
            $table->id();
            // The idempotency key of every consumer; unique, so an event is written once.
            $table->uuid('event_id')->unique();
            $table->string('name', 64);
            $table->jsonb('payload');
            $table->timestampTz('occurred_at')->useCurrent();
            // Null until the broker confirmed the event.
            $table->timestampTz('published_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            // The short class name of the last failure and its sanitised message.
            $table->string('last_error', 240)->nullable();
            $table->timestampTz('next_attempt_at')->useCurrent();
        });

        // The relay scans the unpublished events that are due, oldest first; a partial index stays small however many
        // published rows the table keeps.
        DB::statement('CREATE INDEX outbox_events_due_idx ON outbox_events (next_attempt_at, id) WHERE published_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_events');
    }
};
