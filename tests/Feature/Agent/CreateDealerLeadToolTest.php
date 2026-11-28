<?php

use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionStatus;
use App\Modules\Agent\Tools\CreateDealerLeadTool;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Enums\ListingStatus;
use App\Shared\Llm\FakeLlmClient;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConversationHelpers.php';

it('proposes a lead and never creates one', function () {
    $listing = agentListing(camry(['title' => '2019 Toyota Camry']));

    $outcome = proposeLead($listing->id);
    $call = $outcome->result->toolCalls[1];
    $pending = PendingAction::query()->firstOrFail();

    expect(Lead::query()->count())->toBe(0)
        ->and($call->name)->toBe('create_dealer_lead')
        ->and($call->result->isError)->toBeFalse()
        ->and($call->result->pendingAction?->type)->toBe('create_dealer_lead')
        ->and($pending->status)->toBe(PendingActionStatus::Pending)
        ->and($pending->type)->toBe('create_dealer_lead')
        ->and($pending->payload)->toBe(['listing_id' => $listing->id, 'contact_name' => 'Jane Buyer', 'email' => 'jane.buyer@buyer.example', 'phone' => '+1 403 555 0142', 'message' => 'I would like a test drive.'])
        ->and($pending->summary)->toContain('2019 Toyota Camry')->toContain('Jane Buyer')->toContain('jane.buyer@buyer.example')->toContain('+1 403 555 0142')
        ->and($outcome->pendingAction?->public_id)->toBe($pending->public_id);
});

it('tells the model that the user must confirm, without repeating the contact details', function () {
    $listing = agentListing(camry());

    $outcome = proposeLead($listing->id);
    $content = $outcome->result->toolCalls[1]->result->content;

    expect(decodeToolContent($content)['status'])->toBe('awaiting_user_confirmation')
        ->and($content)->toContain('No request has been sent')
        ->and($content)->not->toContain('jane.buyer')->not->toContain('Jane')->not->toContain('555');
});

it('rejects a listing id that no tool returned in this conversation', function () {
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(
        scriptedTool('t1', 'create_dealer_lead', leadInput($listing->id)),
        scriptedFinal('Sorry.'),
    );

    $outcome = app(ConversationService::class)->turn(null, 'Contact the dealer about listing '.$listing->id, CHAT_ALL_TOOLS);

    expect($outcome->result->toolCalls[0]->result->isError)->toBeTrue()
        ->and($outcome->result->toolCalls[0]->result->content)->toContain('was not returned by any tool in this conversation')
        ->and(PendingAction::query()->count())->toBe(0)
        ->and($outcome->pendingAction)->toBeNull()
        ->and(Lead::query()->count())->toBe(0);
});

it('accepts an id that an earlier turn of the conversation returned', function () {
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(scriptedTool('t1', 'search_listings', ['query' => 'toyota camry']), scriptedFinal('The Camry.'));
    $first = app(ConversationService::class)->turn(null, 'Find a Camry', CHAT_ALL_TOOLS);

    $second = proposeLead($listing->id, $first->conversationId);

    expect($second->pendingAction)->not->toBeNull();
});

it('rejects a sold listing and a listing that does not exist', function (string $case) {
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(scriptedTool('t1', 'search_listings', ['query' => 'toyota camry']), scriptedFinal('The Camry.'));
    $first = app(ConversationService::class)->turn(null, 'Find a Camry', CHAT_ALL_TOOLS);
    $case === 'sold' ? $listing->update(['status' => ListingStatus::Sold]) : $listing->delete();

    $second = proposeLead($listing->id, $first->conversationId);

    expect($second->result->toolCalls[0]->result->isError)->toBeTrue()
        ->and($second->pendingAction)->toBeNull()
        ->and(PendingAction::query()->count())->toBe(0);
})->with(['sold' => 'sold', 'deleted' => 'deleted']);

it('rejects input that does not fit its schema before the tool runs', function (array $bad) {
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(
        scriptedTool('t1', 'search_listings', ['query' => 'toyota camry']),
        scriptedTool('t2', 'create_dealer_lead', leadInput($listing->id, $bad)),
        scriptedFinal('Sorry.'),
    );

    $outcome = app(ConversationService::class)->turn(null, 'Contact the dealer', CHAT_ALL_TOOLS);

    expect($outcome->result->toolCalls[1]->result->isError)->toBeTrue()
        ->and(PendingAction::query()->count())->toBe(0);
})->with([
    'not an email' => [['email' => 'not-an-email']],
    'empty name' => [['contact_name' => '']],
    'blank name' => [['contact_name' => '   ']],
    'phone too long' => [['phone' => str_repeat('1', 33)]],
    'unknown property' => [['status' => 'sent']],
]);

it('has only one pending action per conversation: a new proposal replaces the old one', function () {
    $listing = agentListing(camry());
    $first = proposeLead($listing->id);

    $second = proposeLead($listing->id, $first->conversationId, ['contact_name' => 'Jane Q. Buyer']);

    $actions = PendingAction::query()->orderBy('id')->get();
    expect($actions)->toHaveCount(2)
        ->and($actions[0]->status)->toBe(PendingActionStatus::Replaced)
        ->and($actions[0]->resolved_at)->not->toBeNull()
        ->and($actions[1]->status)->toBe(PendingActionStatus::Pending)
        ->and($second->pendingAction?->public_id)->toBe($actions[1]->public_id);
});

it('lets the database refuse a second pending action of a conversation', function () {
    $listing = agentListing(camry());
    proposeLead($listing->id);
    $pending = PendingAction::query()->firstOrFail();

    expect(fn () => PendingAction::query()->create([
        'public_id' => (string) Str::uuid(), 'conversation_id' => $pending->conversation_id, 'type' => 'create_dealer_lead',
        'payload' => [], 'summary' => 's', 'status' => PendingActionStatus::Pending, 'expires_at' => now()->addMinute(),
    ]))->toThrow(QueryException::class);
});

it('sets the expiry from config', function () {
    config(['agent.actions.expires_after_seconds' => 120]);
    $this->freezeTime();
    $listing = agentListing(camry());

    $outcome = proposeLead($listing->id);

    expect($outcome->pendingAction?->expires_at->timestamp)->toBe(now()->addSeconds(120)->timestamp);
});

it('is offered to the chat run by default, with the four read tools', function () {
    expect(config('agent.chat.tools'))->toBe(['search_listings', 'get_listing', 'compare_listings', 'search_docs', 'create_dealer_lead'])
        ->and(app(CreateDealerLeadTool::class)->name())->toBe('create_dealer_lead');
});
