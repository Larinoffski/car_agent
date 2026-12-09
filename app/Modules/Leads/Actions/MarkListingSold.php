<?php

namespace App\Modules\Leads\Actions;

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Locking\LeadLocks;
use App\Modules\Leads\Locking\LeadLocksBusy;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Marks a listing sold and closes its leads that are still `new`, in one transaction (ADR 0071).
 *
 * Locks the listing, then the new leads in ascending id. A lead that `NotifyDealer` is working on is waited for, not skipped: the
 * listing must not end up sold with a `new` lead beside it, and the wait is bounded by `leads.lock_timeout_ms`, after which the whole
 * transaction is rolled back with `LeadLocksBusy`. When the wait ends the lead is `sent` and is left as it is: whoever locks a
 * lead first decides, and a lead is never both sent and closed.
 */
class MarkListingSold
{
    public function __construct(private readonly LeadLocks $locks) {}

    /**
     * @return int How many leads were closed.
     *
     * @throws ModelNotFoundException when there is no such listing
     * @throws LeadLocksBusy when a lock was not granted in time; nothing was changed
     */
    public function handle(int $listingId): int
    {
        return $this->locks->transaction(function () use ($listingId): int {
            $listing = $this->locks->lockListing($listingId) ?? throw (new ModelNotFoundException)->setModel(Listing::class, [$listingId]);
            $leadIds = $this->locks->lockNewLeads(fn ($query) => $query->where('listing_id', $listing->id));

            $listing->status = ListingStatus::Sold;
            $listing->save();

            return $leadIds === [] ? 0 : Lead::query()->whereIn('id', $leadIds)->update(['status' => LeadStatus::Closed, 'updated_at' => now()]);
        });
    }
}
