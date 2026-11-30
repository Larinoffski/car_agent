<?php

namespace App\Shared\Outbox\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RetryFailedOutboxCommand extends Command
{
    protected $signature = 'outbox:retry-failed {--id= : Re-arm only the parked event with this outbox_events.id}';

    protected $description = 'Re-arm the outbox events the relay parked after too many failed publishes (docs/events.md)';

    public function handle(): int
    {
        $query = DB::table('outbox_events')->whereNull('published_at')->whereNotNull('failed_at');

        $option = $this->option('id');
        if ($option !== null) {
            $id = filter_var($option, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                $this->error('--id must be a positive integer.');

                return self::FAILURE;
            }
            $query->where('id', $id);
        }

        // A fresh attempt count: the event gets its full set of attempts again. last_error stays until the next outcome.
        $rearmed = $query->update(['failed_at' => null, 'attempts' => 0, 'next_attempt_at' => now()]);
        if ($option !== null && $rearmed === 0) {
            $this->error("There is no parked event with id {$option}.");

            return self::FAILURE;
        }

        $this->info("Re-armed {$rearmed} event(s); the relay publishes them on its next run.");

        return self::SUCCESS;
    }
}
