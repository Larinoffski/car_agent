<?php

namespace App\Modules\Agent\Conversation;

/**
 * Where a pending action stands. Only `Pending` can still be confirmed, and only until it expires.
 */
enum PendingActionStatus: string
{
    /** Waiting for the person. */
    case Pending = 'pending';

    /** The person confirmed it and it was carried out. */
    case Confirmed = 'confirmed';

    /** The person declined it. */
    case Declined = 'declined';

    /** The model proposed another action in the conversation, which took its place. */
    case Replaced = 'replaced';

    /** Nobody confirmed it before `expires_at`; recorded when someone tried. */
    case Expired = 'expired';

    /** The person confirmed it, but it could not be carried out: the listing was gone or sold. */
    case Failed = 'failed';
}
