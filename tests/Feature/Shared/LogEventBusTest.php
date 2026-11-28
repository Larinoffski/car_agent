<?php

use App\Shared\Events\EventBus;
use App\Shared\Events\LogEventBus;
use Illuminate\Support\Facades\Log;

it('writes the event to the log', function () {
    Log::spy();

    app(EventBus::class)->publish('lead.created', 'evt-1', ['lead_id' => 7]);

    expect(app(EventBus::class))->toBeInstanceOf(LogEventBus::class);
    Log::shouldHaveReceived('info')->once()->with('Domain event published', [
        'event' => 'lead.created',
        'event_id' => 'evt-1',
        'payload' => ['lead_id' => 7],
    ]);
});
