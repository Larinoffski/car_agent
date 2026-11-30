<?php

namespace App\Modules\Leads\Events;

use App\Modules\Leads\Models\Lead;

/** The domain event of a new lead (ADR 0068). The payload names rows; it holds no contact detail. */
final class LeadCreated
{
    public const string NAME = 'lead.created';

    /** @return array{lead_id: int, listing_id: int, dealer_id: int} */
    public static function payload(Lead $lead, int $dealerId): array
    {
        return ['lead_id' => $lead->id, 'listing_id' => $lead->listing_id, 'dealer_id' => $dealerId];
    }
}
