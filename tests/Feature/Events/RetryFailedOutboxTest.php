<?php

use App\Shared\Events\EventBus;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/EventHelpers.php';

/** A parked event: unpublished, with failed_at set. */
function parkedOutboxEvent(): string
{
    $id = recordOutboxEvent();
    DB::table('outbox_events')->where('event_id', $id)->update(['failed_at' => now(), 'attempts' => 10, 'last_error' => 'EventBusFailure', 'next_attempt_at' => now()->addDay()]);

    return $id;
}

it('re-arms every parked event: it is due again with a fresh attempt count and is published by the relay', function () {
    $bus = new RecordingEventBus;
    $this->app->instance(EventBus::class, $bus);
    $a = parkedOutboxEvent();
    $b = parkedOutboxEvent();

    $this->artisan('outbox:retry-failed')->expectsOutputToContain('Re-armed 2 event(s)')->assertSuccessful();
    $row = DB::table('outbox_events')->where('event_id', $a)->first();
    expect($row?->failed_at)->toBeNull()->and($row?->attempts)->toBe(0);

    $this->artisan('outbox:relay', ['--once' => true])->assertSuccessful();
    expect($bus->ids())->toBe([$a, $b]);
});

it('re-arms one event by id and leaves the others parked', function () {
    $a = parkedOutboxEvent();
    $b = parkedOutboxEvent();
    $idA = (int) DB::table('outbox_events')->where('event_id', $a)->value('id');

    $this->artisan('outbox:retry-failed', ['--id' => $idA])->expectsOutputToContain('Re-armed 1 event(s)')->assertSuccessful();

    expect(DB::table('outbox_events')->where('event_id', $a)->value('failed_at'))->toBeNull()
        ->and(DB::table('outbox_events')->where('event_id', $b)->value('failed_at'))->not->toBeNull();
});

it('fails for an id that is not a parked event, and for an id that is not an integer', function () {
    $id = recordOutboxEvent();
    $rowId = (int) DB::table('outbox_events')->where('event_id', $id)->value('id');

    $this->artisan('outbox:retry-failed', ['--id' => $rowId])->assertFailed();
    $this->artisan('outbox:retry-failed', ['--id' => 'abc'])->assertFailed();
});
