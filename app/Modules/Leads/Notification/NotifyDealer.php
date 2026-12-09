<?php

namespace App\Modules\Leads\Notification;

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Events\LeadCreated;
use App\Modules\Leads\Mail\LeadNotification;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Shared\Events\EventEnvelope;
use App\Shared\Events\PoisonMessage;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Handles `lead.created` (ADR 0069): mails the dealer and marks the lead `sent`, once per event and once per lead.
 *
 * One transaction: the lead row is locked FOR UPDATE, the event id is looked up in `processed_events`, the mail is sent,
 * the lead is marked and the event id recorded; then it commits. Two consumers with the same event queue on the lock
 * and the second finds the first's record. The message is acked by the caller after the commit.
 *
 * Send-then-mark: the mail cannot be part of a database transaction, so a failure has to be one of two. If the process dies after
 * the mail left and before the commit, the event is delivered again and the dealer gets a second mail (the subject names the request, so
 * it is recognisable). The other order, mark first, would lose the mail for good when the process died after the commit. For a
 * sales lead a duplicate is cheaper than a loss. A failure of the mail itself rolls back and is retried.
 * The lock is held while the mail is sent; with the log mailer that is nothing, with SMTP it is bounded by the transport timeout.
 */
class NotifyDealer
{
    public const string CONSUMER = 'leads.notify_dealer';

    /** @throws PoisonMessage when the event can never be handled: another event, no lead id, or a lead that does not exist */
    public function handle(EventEnvelope $event): void
    {
        // The consumer process outlives its messages: what one message put in the log context (ADR 0073) must not reach the next.
        Context::flush();

        $leadId = $event->payload['lead_id'] ?? null;
        if ($event->name !== LeadCreated::NAME || ! is_int($leadId)) {
            throw new PoisonMessage('Not a '.LeadCreated::NAME.' event with an integer lead id: '.$event->name);
        }

        DB::transaction(function () use ($event, $leadId): void {
            $lead = Lead::query()->lockForUpdate()->find($leadId);
            if ($lead === null) {
                throw new PoisonMessage("The lead {$leadId} of the event does not exist.");
            }

            $seen = DB::table('processed_events')->where('consumer', self::CONSUMER)->where('event_id', $event->eventId)->exists();
            if (! $seen && $lead->status === LeadStatus::Closed) {
                // Closed by `listings:mark-sold` or `leads:close-stale` before this event was consumed: nobody is mailed about a closed
                // lead. The event counts as handled (recorded below, acked by the caller); this line is the record of why.
                Log::info('lead.created not delivered: the lead was closed before the event was consumed', ['lead_id' => $lead->id, 'event_id' => $event->eventId]);
            }
            // A lead that is already `sent` was notified under another event id (a duplicated event row): no second mail either.
            // A `closed` lead is not mailed at all (above). Whoever locks the lead first decides: `sent` and `closed` exclude each other.
            if (! $seen && $lead->status === LeadStatus::New) {
                $listing = Listing::query()->withoutEmbedding()->findOrFail($lead->listing_id);
                $dealer = Dealer::query()->findOrFail($listing->dealer_id);
                Mail::to($dealer->email)->send(new LeadNotification($lead, $listing, $dealer));
                $lead->status = LeadStatus::Sent;
                $lead->save();
            }

            DB::table('processed_events')->insertOrIgnore(['consumer' => self::CONSUMER, 'event_id' => $event->eventId, 'processed_at' => now()]);
        });
    }
}
