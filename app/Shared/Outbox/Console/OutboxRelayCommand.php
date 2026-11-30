<?php

namespace App\Shared\Outbox\Console;

use App\Shared\Outbox\OutboxRelay;
use Illuminate\Console\Command;

class OutboxRelayCommand extends Command
{
    protected $signature = 'outbox:relay
        {--once : Publish what is due now and exit (the scheduler runs it this way)}
        {--batch= : Most events per run (default: outbox.relay.batch)}';

    protected $description = 'Publish the due events of the transactional outbox through the event bus (at-least-once)';

    private bool $stop = false;

    public function handle(OutboxRelay $relay): int
    {
        $option = $this->option('batch');
        $batch = $option === null ? config()->integer('outbox.relay.batch') : filter_var($option, FILTER_VALIDATE_INT);
        if ($batch === false || $batch < 1) {
            $this->error('--batch must be a positive integer.');

            return self::FAILURE;
        }

        if ($this->option('once')) {
            $this->report($relay->relay($batch));

            return self::SUCCESS;
        }

        // A signal ends the loop between two runs, never in the middle of an event: that is what SIGTERM of a container is for.
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stop = true;
        });
        $this->info('Relaying; stop with SIGTERM or Ctrl-C.');
        while (! $this->stop) {
            $result = $relay->relay($batch);
            if ($result['published'] > 0 || $result['failed'] > 0) {
                $this->report($result);
            }
            if ($result['published'] === 0) {
                for ($i = 0; $i < config()->integer('outbox.relay.poll_seconds') && ! $this->stop; $i++) {
                    sleep(1);
                }
            }
        }

        return self::SUCCESS;
    }

    /** @param  array{published: int, failed: int}  $result */
    private function report(array $result): void
    {
        $this->info("Published {$result['published']} event(s), {$result['failed']} failed (will be retried).");
    }
}
