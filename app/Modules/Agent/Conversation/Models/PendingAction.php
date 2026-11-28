<?php

namespace App\Modules\Agent\Conversation\Models;

use App\Modules\Agent\Conversation\PendingActionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An action the model proposed that waits for a person's confirmation. The payload holds the contact details of the
 * lead that a confirmation creates; they are stored here and in the lead, and not written to logs.
 *
 * @property int $id
 * @property string $public_id
 * @property int $conversation_id
 * @property string $type
 * @property array{listing_id: int, contact_name?: string, email?: string, phone?: string|null, message?: string|null} $payload Without the contact details once the action ended unconfirmed (scrub).
 * @property string $summary
 * @property PendingActionStatus $status
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $resolved_at
 * @property int|null $lead_id
 */
class PendingAction extends Model
{
    protected $fillable = ['public_id', 'conversation_id', 'type', 'payload', 'summary', 'status', 'expires_at', 'resolved_at', 'lead_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => PendingActionStatus::class,
            'expires_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    /**
     * Removes the contact details from an action that will never be carried out (declined, replaced, expired, failed):
     * the type, the listing, the status and the times stay. Does not save.
     */
    public function scrub(): void
    {
        $listingId = $this->payload['listing_id'];
        $this->payload = ['listing_id' => $listingId];
        $this->summary = "Request about listing {$listingId}. The contact details were removed because it was not sent.";
    }

    public function expired(): bool
    {
        return $this->expires_at->lessThanOrEqualTo(now());
    }
}
