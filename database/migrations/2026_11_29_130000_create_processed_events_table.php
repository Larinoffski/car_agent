<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The events a consumer has handled (ADR 0069). A row is written in the transaction of the change the event
        // caused, so a redelivered or duplicated event finds it and does nothing.
        Schema::create('processed_events', function (Blueprint $table) {
            $table->id();
            $table->string('consumer', 64);
            $table->uuid('event_id');
            $table->timestampTz('processed_at')->useCurrent();

            $table->unique(['consumer', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_events');
    }
};
