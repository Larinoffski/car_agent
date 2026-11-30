<?php

namespace App\Shared\Events\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneEventsCommand extends Command
{
    protected $signature = 'events:prune
        {--days= : Delete records older than this many days (default: outbox.retention_days)}
        {--force : Run outside local and testing}';

    protected $description = 'Delete published outbox events and processed-event records older than a number of days (unpublished and parked events are kept)';

    public function handle(): int
    {
        $option = $this->option('days');
        $days = $option === null ? config()->integer('outbox.retention_days') : filter_var($option, FILTER_VALIDATE_INT);

        if ($days === false || $days < 1) {
            $this->error('--days must be a positive integer.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->laravel->environment(['local', 'testing'])) {
            $this->error('This deletes the records that recognise a redelivered event; outside local and testing it needs --force.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        // Only rows the broker confirmed: an unpublished or parked event is still owed to the dealer.
        $outbox = DB::table('outbox_events')->whereNotNull('published_at')->where('published_at', '<', $cutoff)->delete();
        // The retention must exceed the longest time a message can wait in the retry path or the dead-letter queue before
        // a replay: once its record is gone, a replayed message is no longer recognised as processed (docs/events.md).
        $processed = DB::table('processed_events')->where('processed_at', '<', $cutoff)->delete();

        $this->info("Deleted {$outbox} published outbox event(s) and {$processed} processed-event record(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
