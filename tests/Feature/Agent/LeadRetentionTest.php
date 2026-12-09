<?php

use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Modules\Agent\Conversation\PendingActionStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;
use Psr\Log\LoggerInterface;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConversationHelpers.php';
require_once __DIR__.'/../../Unit/Agent/Helpers.php';

// Where the contact details of a request stay, and where they must not (ADR 0058, docs/agent.md).

/** @return array{0: string, 1: string, 2: int} Conversation id, action id, listing id. */
function proposedLead(): array
{
    $listing = agentListing(camry());
    $outcome = proposeLead($listing->id);

    return [$outcome->conversationId, (string) $outcome->pendingAction?->public_id, $listing->id];
}

function expectScrubbed(PendingAction $action, int $listingId): void
{
    $stored = json_encode([$action->payload, $action->summary], JSON_THROW_ON_ERROR);

    expect($action->payload)->toBe(['listing_id' => $listingId])
        ->and($stored)->not->toContain('Jane')->not->toContain('jane.buyer')->not->toContain('555')->not->toContain('test drive')
        ->and($action->type)->toBe('create_dealer_lead')
        ->and($action->resolved_at)->not->toBeNull();
}

it('scrubs the contact details of a declined action', function () {
    [$conversationId, $actionId, $listingId] = proposedLead();

    app(PendingActionService::class)->decline($conversationId, $actionId);

    $action = PendingAction::query()->firstOrFail();
    expect($action->status)->toBe(PendingActionStatus::Declined);
    expectScrubbed($action, $listingId);
});

it('scrubs the contact details of a replaced action, and keeps those of the new one', function () {
    [$conversationId, , $listingId] = proposedLead();

    proposeLead($listingId, $conversationId, ['contact_name' => 'Jane Q. Buyer']);

    $old = PendingAction::query()->orderBy('id')->firstOrFail();
    $new = PendingAction::query()->orderByDesc('id')->firstOrFail();
    expect($old->status)->toBe(PendingActionStatus::Replaced);
    expectScrubbed($old, $listingId);
    expect($new->payload['contact_name'])->toBe('Jane Q. Buyer')->and($new->summary)->toContain('Jane Q. Buyer');
});

it('scrubs the contact details of an action that expired when someone tried to confirm it', function () {
    config(['agent.actions.expires_after_seconds' => 60]);
    [$conversationId, $actionId, $listingId] = proposedLead();
    $this->travel(2)->minutes();

    expect(fn () => app(PendingActionService::class)->confirm($conversationId, $actionId))->toThrow(Exception::class);

    $action = PendingAction::query()->firstOrFail();
    expect($action->status)->toBe(PendingActionStatus::Expired);
    expectScrubbed($action, $listingId);
});

it('scrubs the contact details of an action that failed because the listing was sold', function () {
    [$conversationId, $actionId, $listingId] = proposedLead();
    Listing::query()->findOrFail($listingId)->update(['status' => ListingStatus::Sold]);

    expect(fn () => app(PendingActionService::class)->confirm($conversationId, $actionId))->toThrow(Exception::class);

    $action = PendingAction::query()->firstOrFail();
    expect($action->status)->toBe(PendingActionStatus::Failed);
    expectScrubbed($action, $listingId);
});

it('keeps the contact details of a confirmed action, in the action and in the lead', function () {
    [$conversationId, $actionId] = proposedLead();

    app(PendingActionService::class)->confirm($conversationId, $actionId);

    $action = PendingAction::query()->firstOrFail();
    expect($action->status)->toBe(PendingActionStatus::Confirmed)
        ->and($action->payload['email'])->toBe('jane.buyer@buyer.example')
        ->and($action->summary)->toContain('Jane Buyer')
        ->and(Lead::query()->firstOrFail()->email)->toBe('jane.buyer@buyer.example');
});

it('does not let a failed insert of the lead carry the contact details into the exception or the log', function () {
    $logger = new RecordingLogger;
    app()->instance('log', $logger);
    app()->instance(LoggerInterface::class, $logger);
    [$conversationId, $actionId] = proposedLead();
    // A name that does not fit the column: the insert fails with a QueryException whose message holds the bound values.
    $action = PendingAction::query()->firstOrFail();
    $action->update(['payload' => [...$action->payload, 'contact_name' => 'Jane Buyer '.str_repeat('x', 300)]]);

    $thrown = null;
    try {
        app(PendingActionService::class)->confirm($conversationId, $actionId);
    } catch (Throwable $e) {
        $thrown = $e;
    }
    $this->postJson("/api/v1/chat/{$conversationId}/actions/{$actionId}/confirm")->assertStatus(500);

    $seen = json_encode([
        $thrown?->getMessage(), (string) $thrown, $thrown?->getPrevious()?->getMessage(),
        array_map(static fn (array $r): array => [$r['message'], array_map(static fn (mixed $c): string => $c instanceof Throwable ? (string) $c : (string) json_encode($c, JSON_PARTIAL_OUTPUT_ON_ERROR), $r['context'])], $logger->records),
    ], JSON_THROW_ON_ERROR);

    expect($thrown)->not->toBeNull()->and($thrown?->getPrevious())->toBeNull()
        ->and($logger->records)->not->toBeEmpty()
        ->and($seen)->not->toContain('jane.buyer')->not->toContain('Jane')->not->toContain('555 0142')->not->toContain('test drive')
        ->and(Lead::query()->count())->toBe(0)
        ->and(PendingAction::query()->firstOrFail()->status)->toBe(PendingActionStatus::Pending);
});
