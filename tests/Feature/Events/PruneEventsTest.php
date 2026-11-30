<?php

use Illuminate\Support\Facades\DB;

require_once __DIR__.'/EventHelpers.php';

/** An outbox row in a given state, $days days old. */
function outboxRowAged(int $days, string $state): string
{
    $id = recordOutboxEvent();
    $when = now()->subDays($days);
    DB::table('outbox_events')->where('event_id', $id)->update(match ($state) {
        'published' => ['occurred_at' => $when, 'published_at' => $when],
        'parked' => ['occurred_at' => $when, 'failed_at' => $when],
        default => ['occurred_at' => $when],
    });

    return $id;
}

function processedEventAged(int $days): string
{
    $id = fake()->uuid();
    DB::table('processed_events')->insert(['consumer' => 'leads.notify_dealer', 'event_id' => $id, 'processed_at' => now()->subDays($days)]);

    return $id;
}

it('deletes published events and processed-event records older than the cutoff, and nothing else', function () {
    $oldPublished = outboxRowAged(40, 'published');
    $recentPublished = outboxRowAged(5, 'published');
    $oldUnpublished = outboxRowAged(40, 'pending');
    $oldParked = outboxRowAged(40, 'parked');
    $oldProcessed = processedEventAged(40);
    $recentProcessed = processedEventAged(5);

    $this->artisan('events:prune', ['--days' => 30])->expectsOutputToContain('Deleted 1 published outbox event(s)')->assertSuccessful();

    expect(DB::table('outbox_events')->pluck('event_id')->all())->toEqualCanonicalizing([$recentPublished, $oldUnpublished, $oldParked])
        ->and(DB::table('outbox_events')->where('event_id', $oldPublished)->exists())->toBeFalse()
        ->and(DB::table('processed_events')->pluck('event_id')->all())->toBe([$recentProcessed])
        ->and($oldProcessed)->not->toBe($recentProcessed);
});

it('takes the retention from the configuration by default', function () {
    config(['outbox.retention_days' => 10]);
    outboxRowAged(11, 'published');
    $kept = outboxRowAged(9, 'published');

    $this->artisan('events:prune')->assertSuccessful();

    expect(DB::table('outbox_events')->pluck('event_id')->all())->toBe([$kept]);
});

it('refuses a number of days that is not a positive integer', function () {
    $this->artisan('events:prune', ['--days' => '0'])->assertFailed();
});

it('refuses to run outside local and testing without --force', function () {
    $old = outboxRowAged(40, 'published');
    $this->app['env'] = 'production';

    $this->artisan('events:prune', ['--days' => 30])->assertFailed();
    expect(DB::table('outbox_events')->where('event_id', $old)->exists())->toBeTrue();

    $this->artisan('events:prune', ['--days' => 30, '--force' => true])->assertSuccessful();
    expect(DB::table('outbox_events')->where('event_id', $old)->exists())->toBeFalse();
});
