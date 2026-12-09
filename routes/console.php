<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Conversations hold the contact details a user typed; they are kept for agent.retention.conversation_days (docs/agent.md).
// --force because the command refuses to run outside local and testing without it.
Schedule::command('conversations:purge --force')->daily();

// The outbox relay for a stack without a long-running worker (ADR 0068): a run publishes what is due and exits. Two
// runs at once are safe (FOR UPDATE SKIP LOCKED). Where `php artisan outbox:relay` runs as a service, this adds nothing but a safety net.
Schedule::command('outbox:relay --once')->everyMinute();

// Published outbox events and processed-event records older than outbox.retention_days (docs/events.md); --force as above.
Schedule::command('events:prune --force')->daily();
