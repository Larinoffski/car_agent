<?php

use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Modules\Agent\Conversation\PendingActionStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Models\Listing;
use App\Shared\Outbox\Outbox;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @return array{0: string, 1: string, 2: Listing} Conversation id, action id, listing. */
function outboxPendingLead(): array
{
    $listing = Listing::factory()->create();
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    $action = PendingAction::query()->create([
        'public_id' => Str::uuid()->toString(), 'conversation_id' => $conversation->id, 'type' => 'create_dealer_lead',
        'payload' => ['listing_id' => $listing->id, 'contact_name' => 'Jane Buyer', 'email' => 'jane.buyer@buyer.example', 'phone' => '+1 403 555 0142', 'message' => 'Test drive?'],
        'summary' => 's', 'status' => PendingActionStatus::Pending, 'expires_at' => now()->addMinutes(10),
    ]);

    return [$conversation->public_id, $action->public_id, $listing];
}

it('writes lead.created to the outbox in the transaction that creates the lead, with identifiers only', function () {
    [$conversationId, $actionId, $listing] = outboxPendingLead();

    app(PendingActionService::class)->confirm($conversationId, $actionId);
    $lead = Lead::query()->firstOrFail();
    $row = DB::table('outbox_events')->first();

    expect(DB::table('outbox_events')->count())->toBe(1)
        ->and($row?->name)->toBe('lead.created')
        ->and(Str::isUuid((string) $row?->event_id))->toBeTrue()
        ->and($row?->published_at)->toBeNull()
        ->and(json_decode((string) $row?->payload, true))->toEqualCanonicalizing(['lead_id' => $lead->id, 'listing_id' => $listing->id, 'dealer_id' => $listing->dealer_id])
        ->and((string) $row?->payload)->not->toContain('jane')->not->toContain('Jane')->not->toContain('555');
});

it('writes one event for a repeated confirmation', function () {
    [$conversationId, $actionId] = outboxPendingLead();
    $service = app(PendingActionService::class);

    $service->confirm($conversationId, $actionId);
    $service->confirm($conversationId, $actionId);

    expect(Lead::query()->count())->toBe(1)->and(DB::table('outbox_events')->count())->toBe(1);
});

it('leaves no lead when the event cannot be written', function () {
    [$conversationId, $actionId] = outboxPendingLead();
    DB::statement('ALTER TABLE outbox_events ADD CONSTRAINT outbox_refuses CHECK (false)');

    expect(fn () => app(PendingActionService::class)->confirm($conversationId, $actionId))->toThrow(QueryException::class);

    expect(Lead::query()->count())->toBe(0)->and(DB::table('outbox_events')->count())->toBe(0)
        ->and(PendingAction::query()->firstOrFail()->status)->toBe(PendingActionStatus::Pending);
});

it('leaves no event when the lead cannot be created', function () {
    [$conversationId, $actionId] = outboxPendingLead();
    DB::statement('ALTER TABLE leads ADD CONSTRAINT leads_refuses CHECK (false)');

    expect(fn () => app(PendingActionService::class)->confirm($conversationId, $actionId))->toThrow(RuntimeException::class);

    expect(Lead::query()->count())->toBe(0)->and(DB::table('outbox_events')->count())->toBe(0);
});

it('leaves neither lead nor event when the confirmation fails after both were written', function () {
    [$conversationId, $actionId] = outboxPendingLead();
    DB::statement('ALTER TABLE conversation_messages ADD CONSTRAINT messages_refuse CHECK (false)');

    expect(fn () => app(PendingActionService::class)->confirm($conversationId, $actionId))->toThrow(QueryException::class);

    expect(Lead::query()->count())->toBe(0)->and(DB::table('outbox_events')->count())->toBe(0);
});

it('refuses to record an event outside a transaction', function () {
    // The test itself runs in a transaction, so the check is made on a connection without one.
    DB::rollBack();
    try {
        expect(DB::transactionLevel())->toBe(0);
        expect(fn () => app(Outbox::class)->record('lead.created', ['lead_id' => 1]))->toThrow(LogicException::class);
    } finally {
        DB::beginTransaction();
    }
});
