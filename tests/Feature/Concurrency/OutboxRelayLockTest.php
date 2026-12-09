<?php

use App\Shared\Outbox\Outbox;
use App\Shared\Outbox\OutboxRelay;
use Illuminate\Support\Facades\DB;
use Psr\Log\NullLogger;

require_once __DIR__.'/../Events/EventHelpers.php';

// Two relays on two database connections, committed rows, cleanup by hand (like ConfirmLockTest).

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE outbox_events RESTART IDENTITY');
});

afterEach(function () {
    DB::statement('TRUNCATE outbox_events RESTART IDENTITY');
});

it('never lets two relays publish the same event while one holds it', function () {
    DB::connectUsing('relay_b', (array) config('database.connections.'.config('database.default')));
    $ids = [];
    foreach ([1, 2] as $leadId) {
        $ids[] = DB::transaction(fn (): string => app(Outbox::class)->record('lead.created', ['lead_id' => $leadId]));
    }

    $busA = new RecordingEventBus;
    $busB = new RecordingEventBus;
    $relayB = new OutboxRelay(DB::connection('relay_b'), $busB, new NullLogger);
    $resultB = null;
    // Relay A is inside the publish of the first event, with its row locked, when relay B runs on its own connection.
    $busA->afterPublish = function () use ($relayB, &$resultB): void {
        $resultB = $relayB->relay(10);
    };
    $relayA = new OutboxRelay(DB::connection(), $busA, new NullLogger);

    $relayA->relay(1);

    expect($busA->ids())->toBe([$ids[0]])
        ->and($busB->ids())->toBe([$ids[1]])
        ->and($resultB)->toBe(['published' => 1, 'failed' => 0])
        ->and(DB::table('outbox_events')->whereNull('published_at')->count())->toBe(0);
});

it('lets a second relay take an event again once the first rolled back', function () {
    DB::connectUsing('relay_b', (array) config('database.connections.'.config('database.default')));
    $id = DB::transaction(fn (): string => app(Outbox::class)->record('lead.created', ['lead_id' => 1]));
    $busA = new RecordingEventBus;
    $busA->afterPublish = function (): never {
        throw new Error('simulated crash');
    };
    try {
        (new OutboxRelay(DB::connection(), $busA, new NullLogger))->relay(1);
    } catch (Error) {
    }
    $busB = new RecordingEventBus;

    (new OutboxRelay(DB::connection('relay_b'), $busB, new NullLogger))->relay(1);

    expect($busB->ids())->toBe([$id]);
});
