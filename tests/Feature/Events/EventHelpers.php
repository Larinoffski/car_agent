<?php

use App\Shared\Events\EventBus;
use App\Shared\Outbox\Outbox;
use Illuminate\Support\Facades\DB;

// Helpers of the tests of the outbox and the consumer; each test file requires it, so a file can be run alone.

/** An event bus that remembers what it was given and can be told to fail. */
final class RecordingEventBus implements EventBus
{
    /** @var list<array{name: string, event_id: string, payload: array<string, mixed>}> */
    public array $published = [];

    /** @var (Closure(string): void)|null Called with the event id after the event was recorded as published. */
    public ?Closure $afterPublish = null;

    public ?Throwable $fails = null;

    /** @var array<string, Throwable> Failures for single event ids. */
    public array $failsFor = [];

    public function publish(string $name, string $eventId, array $payload): void
    {
        if (isset($this->failsFor[$eventId])) {
            throw $this->failsFor[$eventId];
        }
        if ($this->fails !== null) {
            throw $this->fails;
        }
        $this->published[] = ['name' => $name, 'event_id' => $eventId, 'payload' => $payload];
        if ($this->afterPublish !== null) {
            ($this->afterPublish)($eventId);
        }
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_column($this->published, 'event_id');
    }
}

/** @param  array<string, mixed>  $payload */
function recordOutboxEvent(array $payload = ['lead_id' => 1, 'listing_id' => 2, 'dealer_id' => 3], string $name = 'lead.created'): string
{
    return DB::transaction(fn (): string => app(Outbox::class)->record($name, $payload));
}
