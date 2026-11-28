<?php

use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Shared\Llm\FakeLlmClient;
use Psr\Log\LoggerInterface;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConversationHelpers.php';
require_once __DIR__.'/../../Unit/Agent/Helpers.php';

it('writes none of the contact details to the log, whichever way the flow goes', function () {
    $logger = new RecordingLogger;
    app()->instance('log', $logger);
    app()->instance(LoggerInterface::class, $logger);
    $listing = agentListing(camry());
    $unseen = agentListing(camry(['title' => '2020 Honda Civic', 'make' => 'Honda', 'model' => 'Civic', 'description' => 'Sporty hatchback.']));

    $first = proposeLead($listing->id);
    // A rejected proposal (an id never seen), an invalid one, and a provider failure.
    app(FakeLlmClient::class)->push(
        scriptedTool('t5', 'create_dealer_lead', leadInput($unseen->id)),
        scriptedTool('t6', 'create_dealer_lead', leadInput($listing->id, ['email' => 'jane.buyer.bad'])),
        scriptedFinal('Sorry.', id: 'f5'),
    );
    app(ConversationService::class)->turn($first->conversationId, 'Contact them again, jane.buyer@buyer.example', CHAT_ALL_TOOLS);
    app(PendingActionService::class)->confirm($first->conversationId, (string) $first->pendingAction?->public_id);

    $logged = json_encode($logger->records, JSON_THROW_ON_ERROR);

    expect($logger->records)->not->toBeEmpty()
        ->and($logged)->not->toContain('jane.buyer')->not->toContain('Jane')->not->toContain('Buyer')->not->toContain('555 0142')->not->toContain('test drive');
});
