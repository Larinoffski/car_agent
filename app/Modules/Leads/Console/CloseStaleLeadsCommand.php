<?php

namespace App\Modules\Leads\Console;

use App\Modules\Leads\Actions\CloseStaleLeads;
use App\Modules\Leads\Locking\LeadLocksBusy;
use Illuminate\Console\Command;

class CloseStaleLeadsCommand extends Command
{
    protected $signature = 'leads:close-stale {--days= : Close new leads older than this many days (default: leads.stale_days)}';

    protected $description = 'Close the leads that have been new for longer than the cutoff, in batches; leads locked right now are skipped';

    public function handle(CloseStaleLeads $action): int
    {
        $option = $this->option('days');
        $days = $option === null ? config()->integer('leads.stale_days') : filter_var($option, FILTER_VALIDATE_INT);
        if ($days === false || $days < 1) {
            $this->error('--days must be a positive integer.');

            return self::FAILURE;
        }

        try {
            $closed = $action->handle($days);
        } catch (LeadLocksBusy $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Closed {$closed} stale lead(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
