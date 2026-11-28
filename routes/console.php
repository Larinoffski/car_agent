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
