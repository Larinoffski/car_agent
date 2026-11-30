<?php

namespace App\Modules\Agent\Conversation;

use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationMessage;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Loop\SystemPrompt;
use App\Modules\Agent\Tools\PendingActionProposal;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Events\LeadCreated;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\TextBlock;
use App\Shared\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The life of a pending action (ADR 0058). `propose` stores what the model asked for and does nothing else. `confirm`
 * and `decline` are called by a person's HTTP request, never by the model, and `confirm` is the only place in the
 * application that creates a Lead.
 *
 * Both lock the conversation row for their short transaction, so two confirmations of one action run one after the
 * other (a repeated or concurrent confirm finds the action confirmed and returns it), and refuse a conversation that
 * is busy with a turn (ConversationBusy), so an outcome never lands in the middle of a run.
 *
 * The `lead.created` event goes to the outbox in the same transaction as the lead (ADR 0068).
 */
final class PendingActionService
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * Stores the proposal as the one pending action of the conversation; one that was pending is replaced. Call it
     * inside the transaction of the turn, which holds the lock.
     */
    public function propose(Conversation $conversation, PendingActionProposal $proposal): PendingAction
    {
        foreach (PendingAction::query()->where('conversation_id', $conversation->id)->where('status', PendingActionStatus::Pending)->get() as $old) {
            $old->status = PendingActionStatus::Replaced;
            $old->resolved_at = CarbonImmutable::now();
            $old->scrub();
            $old->save();
        }

        return PendingAction::query()->create([
            'public_id' => Str::uuid()->toString(),
            'conversation_id' => $conversation->id,
            'type' => $proposal->type,
            'payload' => $proposal->payload,
            'summary' => $proposal->summary,
            'status' => PendingActionStatus::Pending,
            'expires_at' => now()->addSeconds(config()->integer('agent.actions.expires_after_seconds')),
        ]);
    }

    /** The action that waits for the person now: pending and not expired. */
    public function current(Conversation $conversation): ?PendingAction
    {
        return PendingAction::query()->where('conversation_id', $conversation->id)->where('status', PendingActionStatus::Pending)
            ->where('expires_at', '>', now())->first();
    }

    /**
     * @throws ConversationNotFound
     * @throws ConversationBusy
     * @throws PendingActionNotFound
     * @throws ActionRejected
     */
    public function confirm(string $conversationId, string $actionId): PendingAction
    {
        return $this->resolve($conversationId, $actionId, true);
    }

    /**
     * @throws ConversationNotFound
     * @throws ConversationBusy
     * @throws PendingActionNotFound
     * @throws ActionRejected
     */
    public function decline(string $conversationId, string $actionId): PendingAction
    {
        return $this->resolve($conversationId, $actionId, false);
    }

    private function resolve(string $conversationId, string $actionId, bool $confirm): PendingAction
    {
        /** @var array{0: PendingAction, 1: ActionRejected|null} $done */
        $done = DB::transaction(function () use ($conversationId, $actionId, $confirm): array {
            $conversation = Conversation::lockedByPublicId($conversationId);
            // An outcome never lands in the middle of a run: the client retries when the turn is over.
            if ($conversation->isBusy()) {
                throw ConversationBusy::running();
            }
            $action = Str::isUuid($actionId)
                ? PendingAction::query()->where('conversation_id', $conversation->id)->where('public_id', $actionId)->first()
                : null;
            if ($action === null) {
                throw new PendingActionNotFound;
            }

            $wanted = $confirm ? PendingActionStatus::Confirmed : PendingActionStatus::Declined;
            if ($action->status === $wanted) {
                return [$action, null]; // idempotent: the same answer again
            }
            if ($action->status !== PendingActionStatus::Pending) {
                return [$action, ActionRejected::notPending($action->status)];
            }

            $listingId = $action->payload['listing_id'];
            if ($action->expired()) {
                $this->close($conversation, $action, PendingActionStatus::Expired, "The pending action {$action->type} for listing {$listingId} expired before the user confirmed it. No request was created. Propose it again only if the user still wants it.");

                return [$action, ActionRejected::expired()];
            }
            if (! $confirm) {
                $this->close($conversation, $action, PendingActionStatus::Declined, "The user declined the pending action {$action->type} for listing {$listingId}. No request was created. Do not propose it again unless the user asks.");

                return [$action, null];
            }

            // Position 2 of the lock order (LeadLocks, ADR 0071), after the conversation row: the listing is locked for share before the
            // question whether it is still active. `listings:mark-sold` locks it for update, so a confirmation either finishes before the
            // listing is marked sold, and its lead is closed with the others, or waits and then finds the listing sold.
            $listing = Listing::query()->withoutEmbedding()->sharedLock()->find($listingId);
            if ($listing === null || $listing->status !== ListingStatus::Active) {
                $this->close($conversation, $action, PendingActionStatus::Failed, "The user confirmed the pending action {$action->type}, but listing {$listingId} is no longer available. No request was created.");

                return [$action, ActionRejected::listingUnavailable()];
            }

            try {
                $lead = Lead::query()->create([
                    'listing_id' => $listing->id,
                    'contact_name' => $action->payload['contact_name'] ?? '',
                    'email' => $action->payload['email'] ?? '',
                    'phone' => $action->payload['phone'] ?? null,
                    'message' => $action->payload['message'] ?? null,
                    'status' => LeadStatus::New,
                ]);
            } catch (QueryException $e) {
                // The message of a QueryException holds the SQL with the bound values: the contact details. It goes
                // neither up the stack, where the handler would log it, nor into `previous`, which is logged as well.
                throw new RuntimeException("The lead could not be stored (SQLSTATE {$e->getCode()}).");
            }
            // The event of the lead is written in this transaction (ADR 0068): no lead without it, no event without a lead.
            $this->outbox->record(LeadCreated::NAME, LeadCreated::payload($lead, $listing->dealer_id));
            $action->lead_id = $lead->id;
            $this->close($conversation, $action, PendingActionStatus::Confirmed, "The user confirmed the pending action {$action->type} for listing {$listingId}. The request to the dealer was created. Do not propose it again.");

            return [$action, null];
        });

        [$action, $rejection] = $done;
        if ($rejection !== null) {
            throw $rejection;
        }

        return $action;
    }

    /** Ends the action and tells the conversation, so the model knows on its next turn. The notice holds no contact details. */
    private function close(Conversation $conversation, PendingAction $action, PendingActionStatus $status, string $notice): void
    {
        $action->status = $status;
        $action->resolved_at = CarbonImmutable::now();
        if ($status !== PendingActionStatus::Confirmed) {
            $action->scrub();
        }
        $action->save();

        ConversationMessage::query()->create([
            'conversation_id' => $conversation->id,
            'turn_id' => null,
            'position' => $conversation->nextMessagePosition(),
            'role' => Role::User->value,
            'content' => MessageCodec::encode(new Message(Role::User, [new TextBlock(SystemPrompt::OUTCOME_MARKER.' '.$notice)])),
        ]);
    }
}
