<?php

use App\Shared\Events\EventBus;
use App\Shared\Events\EventBusFailure;
use App\Shared\Events\EventBusUnavailable;
use App\Shared\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mailer\Exception\TransportException;

require_once __DIR__.'/EventHelpers.php';
require_once __DIR__.'/../Shared/LogCapture.php';

beforeEach(function () {
    $this->bus = new RecordingEventBus;
    $this->app->instance(EventBus::class, $this->bus);
});

it('publishes a due event through the event bus and marks it published', function () {
    $id = recordOutboxEvent(['lead_id' => 7, 'listing_id' => 8, 'dealer_id' => 9]);

    $result = app(OutboxRelay::class)->relay(10);

    $row = DB::table('outbox_events')->where('event_id', $id)->first();
    expect($result)->toBe(['published' => 1, 'failed' => 0])
        ->and($this->bus->published)->toHaveCount(1)
        ->and($this->bus->published[0]['name'])->toBe('lead.created')
        ->and($this->bus->published[0]['event_id'])->toBe($id)
        ->and($this->bus->published[0]['payload'])->toEqualCanonicalizing(['lead_id' => 7, 'listing_id' => 8, 'dealer_id' => 9])
        ->and($row?->published_at)->not->toBeNull();
});

it('does not publish an event twice', function () {
    recordOutboxEvent();

    app(OutboxRelay::class)->relay(10);
    $second = app(OutboxRelay::class)->relay(10);

    expect($second)->toBe(['published' => 0, 'failed' => 0])->and($this->bus->published)->toHaveCount(1);
});

it('publishes oldest first and stops at the batch size', function () {
    $ids = [recordOutboxEvent(), recordOutboxEvent(), recordOutboxEvent()];

    app(OutboxRelay::class)->relay(2);

    expect($this->bus->ids())->toBe([$ids[0], $ids[1]])
        ->and(DB::table('outbox_events')->whereNull('published_at')->count())->toBe(1);
});

it('records a failure, schedules the next attempt with exponential backoff and tries again when it is due', function () {
    $this->travelTo(now()->startOfSecond());
    $id = recordOutboxEvent();
    $this->bus->fails = new EventBusFailure('RabbitMQ did not confirm event');

    $first = app(OutboxRelay::class)->relay(10);
    $row = DB::table('outbox_events')->where('event_id', $id)->first();
    expect($first)->toBe(['published' => 0, 'failed' => 1])
        ->and($row?->published_at)->toBeNull()
        ->and($row?->attempts)->toBe(1)
        ->and($row?->last_error)->toContain('EventBusFailure')->toContain('did not confirm')
        ->and(CarbonImmutable::parse((string) $row?->next_attempt_at)->diffInSeconds(now()))->toEqual(-5.0);

    // Not due yet: nothing is tried.
    expect(app(OutboxRelay::class)->relay(10))->toBe(['published' => 0, 'failed' => 0]);

    $this->travel(6)->seconds();
    app(OutboxRelay::class)->relay(10);
    $row = DB::table('outbox_events')->where('event_id', $id)->first();
    expect($row?->attempts)->toBe(2)
        ->and(CarbonImmutable::parse((string) $row?->next_attempt_at)->diffInSeconds(now()))->toEqual(-10.0);

    // The broker is back.
    $this->bus->fails = null;
    $this->travel(11)->seconds();
    expect(app(OutboxRelay::class)->relay(10))->toBe(['published' => 1, 'failed' => 0])
        ->and(DB::table('outbox_events')->where('event_id', $id)->value('published_at'))->not->toBeNull();
});

it('caps the backoff', function () {
    config(['outbox.backoff_base_seconds' => 5, 'outbox.backoff_max_seconds' => 60]);
    $this->travelTo(now()->startOfSecond());
    $id = recordOutboxEvent();
    DB::table('outbox_events')->where('event_id', $id)->update(['attempts' => 20]);
    $this->bus->fails = new RuntimeException('down');

    app(OutboxRelay::class)->relay(10);

    expect(CarbonImmutable::parse((string) DB::table('outbox_events')->where('event_id', $id)->value('next_attempt_at'))->diffInSeconds(now()))->toEqual(-60.0);
});

it('lets one failing event wait while the next ones are published', function () {
    $this->travelTo(now()->startOfSecond());
    $first = recordOutboxEvent();
    $this->bus->fails = new RuntimeException('down');
    app(OutboxRelay::class)->relay(1);
    $this->bus->fails = null;
    $second = recordOutboxEvent();

    app(OutboxRelay::class)->relay(10);

    expect($this->bus->ids())->toBe([$second])
        ->and(DB::table('outbox_events')->where('event_id', $first)->value('published_at'))->toBeNull();
});

it('does not let one failing event block the next ones in the same run', function () {
    $this->travelTo(now()->startOfSecond());
    $bad = recordOutboxEvent(['lead_id' => 1]);
    $good = recordOutboxEvent(['lead_id' => 2]);
    $this->bus->failsFor = [$bad => new EventBusFailure('RabbitMQ returned event as unroutable')];

    $result = app(OutboxRelay::class)->relay(10);

    expect($result)->toBe(['published' => 1, 'failed' => 1])
        ->and($this->bus->ids())->toBe([$good])
        ->and(DB::table('outbox_events')->where('event_id', $bad)->value('attempts'))->toBe(1);
});

it('stops the run at a failure of the bus itself: every other event would fail the same way', function () {
    $first = recordOutboxEvent();
    $second = recordOutboxEvent();
    $this->bus->fails = new EventBusUnavailable('RabbitMQ did not confirm event within 5s.');

    $result = app(OutboxRelay::class)->relay(10);

    expect($result)->toBe(['published' => 0, 'failed' => 1])
        ->and(DB::table('outbox_events')->where('event_id', $first)->value('attempts'))->toBe(1)
        ->and(DB::table('outbox_events')->where('event_id', $second)->value('attempts'))->toBe(0);
});

it('parks an event at the attempt limit, logs it once at error level and no longer scans it', function () {
    config(['outbox.max_attempts' => 3]);
    $log = captureLog();
    $this->travelTo(now()->startOfSecond());
    $id = recordOutboxEvent();
    $this->bus->fails = new EventBusFailure('RabbitMQ returned event as unroutable');

    foreach ([1, 2, 3] as $_) {
        app(OutboxRelay::class)->relay(10);
        $this->travel(301)->seconds();
    }

    $row = DB::table('outbox_events')->where('event_id', $id)->first();
    $errors = array_filter(capturedRecords($log), static fn (array $r): bool => $r['level_name'] === 'ERROR');
    expect($row?->attempts)->toBe(3)
        ->and($row?->failed_at)->not->toBeNull()
        ->and($row?->published_at)->toBeNull()
        ->and($errors)->toHaveCount(1);

    // Parked: not scanned, whatever the clock says and whether or not the bus is back.
    $this->bus->fails = null;
    $this->travel(1)->days();
    expect(app(OutboxRelay::class)->relay(10))->toBe(['published' => 0, 'failed' => 0])
        ->and($this->bus->published)->toBe([])
        ->and(DB::table('outbox_events')->where('event_id', $id)->value('attempts'))->toBe(3);
});

it('does not park an event for a failure of the bus itself, however often it happens', function () {
    config(['outbox.max_attempts' => 2]);
    $this->travelTo(now()->startOfSecond());
    $id = recordOutboxEvent();
    $this->bus->fails = new EventBusUnavailable('down');

    foreach ([1, 2, 3] as $_) {
        app(OutboxRelay::class)->relay(10);
        $this->travel(301)->seconds();
    }

    $row = DB::table('outbox_events')->where('event_id', $id)->first();
    expect($row?->attempts)->toBe(3)->and($row?->failed_at)->toBeNull();
});

it('keeps contact details and long text out of last_error', function () {
    $id = recordOutboxEvent();
    $this->bus->fails = new EventBusFailure('Failed for jane.buyer@buyer.example, call +1 403 555 0142 '.str_repeat('x', 500));

    app(OutboxRelay::class)->relay(10);
    $error = (string) DB::table('outbox_events')->where('event_id', $id)->value('last_error');

    expect($error)->not->toContain('jane')->not->toContain('buyer.example')->not->toContain('555')
        ->and($error)->toContain('[email]')
        ->and(mb_strlen($error))->toBeLessThanOrEqual(240);
});

it('treats a crash between the publish and the mark as a duplicate publish on the next run', function () {
    $id = recordOutboxEvent();
    // The process dies after the broker confirmed the event and before the row was marked: the Error is not an
    // Exception, so the relay does not record it as a failure; the transaction rolls back like a lost connection.
    $this->bus->afterPublish = function (): never {
        throw new Error('simulated crash');
    };
    expect(fn () => app(OutboxRelay::class)->relay(10))->toThrow(Error::class, 'simulated crash');
    expect(DB::table('outbox_events')->where('event_id', $id)->value('published_at'))->toBeNull();

    $this->bus->afterPublish = null;
    app(OutboxRelay::class)->relay(10);

    // At-least-once: the same event id reached the broker twice, which the consumer tolerates.
    expect($this->bus->ids())->toBe([$id, $id])
        ->and(DB::table('outbox_events')->where('event_id', $id)->value('published_at'))->not->toBeNull();
});

it('runs from the command with a batch size and reports what it did', function () {
    recordOutboxEvent();
    recordOutboxEvent();

    $this->artisan('outbox:relay', ['--once' => true, '--batch' => 1])->expectsOutputToContain('Published 1 event')->assertSuccessful();

    expect($this->bus->published)->toHaveCount(1);
});

it('refuses a batch size that is not a positive integer', function () {
    $this->artisan('outbox:relay', ['--once' => true, '--batch' => '0'])->assertFailed();
});

it('keeps the message of an arbitrary failure out of last_error and the log: it can hold a name, an address or a subject', function () {
    $log = captureLog();
    $id = recordOutboxEvent();
    $this->bus->fails = new TransportException('Rejected <anna.p@mail.example>, subject "Request #4 about BMW of Anna Petrova", contact Anna Petrova');

    app(OutboxRelay::class)->relay(10);

    $error = (string) DB::table('outbox_events')->where('event_id', $id)->value('last_error');
    $logged = (string) file_get_contents($log);
    expect($error)->toBe('TransportException')
        ->and($logged)->toContain('TransportException')
        ->and($logged)->not->toContain('Anna')->not->toContain('anna.p')->not->toContain('Request #4');
});
