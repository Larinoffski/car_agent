<?php

namespace App\Modules\Leads\Actions;

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Locking\LeadLocks;
use App\Modules\Leads\Locking\LeadLocksBusy;
use App\Modules\Leads\Models\Lead;

/**
 * Closes the `new` leads older than a number of days, one batch per transaction (ADR 0071).
 *
 * A lead that is locked right now, by `NotifyDealer` or by `MarkListingSold`, is skipped (`SKIP LOCKED`), not waited for: it is being
 * dealt with, and if that fails and leaves it `new` the next run finds it. So this writer never waits for a row and a batch cannot get
 * stuck behind a slow mail. Each batch is still locked in ascending id in one statement, like every writer of leads.
 */
class CloseStaleLeads
{
    public function __construct(private readonly LeadLocks $locks) {}

    /**
     * @return int How many leads were closed.
     *
     * @throws LeadLocksBusy when a lock was not granted in time; the batch in hand was not changed
     */
    public function handle(int $days): int
    {
        $cutoff = now()->subDays($days);
        $batch = config()->integer('leads.close_batch');
        $total = 0;

        do {
            $closed = $this->locks->transaction(function () use ($cutoff, $batch): int {
                $ids = $this->locks->lockNewLeads(fn ($query) => $query->where('created_at', '<', $cutoff), $batch, skipLocked: true);

                return $ids === [] ? 0 : Lead::query()->whereIn('id', $ids)->update(['status' => LeadStatus::Closed, 'updated_at' => now()]);
            });
            $total += $closed;
        } while ($closed > 0);

        return $total;
    }
}
