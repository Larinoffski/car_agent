<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Leads\Models\Lead;

require_once __DIR__.'/../Agent/Helpers.php';

// The whole flow over HTTP with the stand-in model: no scripted turns.

it('runs a session end to end with the rule-based model: ask, ask about a policy, propose, "yes", confirm, confirm again', function () {
    config(['llm.provider' => 'rule_based']);
    $listing = agentListing(camry(['title' => '2019 Toyota Camry']));
    $document = agentDocument('Warranty: the powertrain is covered for five years.', topic: DocumentTopic::Warranty);

    $first = $this->postJson('/api/v1/chat', ['message' => 'toyota camry'])->assertOk()->assertValidResponse(200);
    $id = $first->json('conversation_id');
    expect($first->json('listing_ids'))->toBe([$listing->id])->and($first->json('answer'))->toContain("#{$listing->id} 2019 Toyota Camry");

    $docs = $this->postJson('/api/v1/chat', ['message' => 'What is the powertrain warranty?', 'conversation_id' => $id])->assertOk()->assertValidResponse(200);
    expect($docs->json('citations.0.document_id'))->toBe($document->id);

    $proposal = $this->postJson('/api/v1/chat', ['message' => "Please contact the dealer about listing {$listing->id}, name Jane Buyer, email jane@buyer.example", 'conversation_id' => $id])->assertOk()->assertValidResponse(200);
    expect($proposal->json('pending_action.type'))->toBe('create_dealer_lead')->and(Lead::query()->count())->toBe(0);

    $yes = $this->postJson('/api/v1/chat', ['message' => 'yes, confirm', 'conversation_id' => $id])->assertOk()->assertValidResponse(200);
    expect(Lead::query()->count())->toBe(0)->and($yes->json('pending_action.id'))->toBe($proposal->json('pending_action.id'));

    $actionId = $proposal->json('pending_action.id');
    $this->postJson("/api/v1/chat/{$id}/actions/{$actionId}/confirm")->assertOk()->assertValidResponse(200);
    $this->postJson("/api/v1/chat/{$id}/actions/{$actionId}/confirm")->assertOk();

    expect(Lead::query()->count())->toBe(1)->and(Lead::query()->firstOrFail()->email)->toBe('jane@buyer.example');
    $this->getJson("/api/v1/chat/{$id}")->assertOk()->assertValidResponse(200)->assertJsonPath('pending_action', null);
});
