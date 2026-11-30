<?php

use App\Modules\Agent\Conversation\ConversationService;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmRequestRejected;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConversationHelpers.php';
require_once __DIR__.'/../Shared/LogCapture.php';

// ADR 0064: `llm_calls` and the logs say what happened, never what was said. A conversation holds contact details.

it('lets no contact detail reach llm_calls or the log, in a run that proposes a lead and in one whose provider fails', function () {
    $log = captureLog();
    $listing = agentListing(camry());

    // The user's email is in the message, in the model's tool input and in its text; the run proposes a lead.
    $outcome = proposeLead($listing->id);
    // The next turn: the provider rejects the request and, as some do, echoes the email in its message.
    app(FakeLlmClient::class)->push(new LlmRequestRejected('Bad request: the text "jane.buyer@buyer.example, +1 403 555 0142" is not allowed'));
    $second = app(ConversationService::class)->turn($outcome->conversationId, 'My phone is +1 403 555 0142, call me.', CHAT_ALL_TOOLS);

    $traces = json_encode(DB::table('llm_calls')->get(), JSON_THROW_ON_ERROR);
    $logged = (string) file_get_contents($log);
    expect($second->result->stopCause->value)->toBe('provider_error')
        ->and(DB::table('llm_calls')->count())->toBeGreaterThanOrEqual(4)
        ->and(DB::table('llm_calls')->whereNotNull('error_class')->count())->toBe(1)
        ->and($logged)->toContain('The model client failed.')
        ->and($traces)->not->toContain('jane.buyer')->not->toContain('555')->not->toContain('Contact the dealer')
        ->and($logged)->not->toContain('jane.buyer')->not->toContain('555');
});

it('logs only the class of a client failure that is not an LlmException', function () {
    $log = captureLog();
    app(FakeLlmClient::class)->push(new RuntimeException('Client error: {"text":"Anna Petrova, 12 Elm Street, anna.p@mail.example"}'));

    $outcome = app(ConversationService::class)->turn(null, 'Anna Petrova, 12 Elm Street', CHAT_READ_TOOLS);

    $logged = (string) file_get_contents($log);
    expect($outcome->result->stopCause->value)->toBe('provider_error')
        ->and($logged)->toContain('The model client failed.')->toContain('RuntimeException')
        ->and($logged)->not->toContain('Petrova')->not->toContain('Elm Street')->not->toContain('anna.p')
        ->and(DB::table('llm_calls')->whereNotNull('error_class')->value('error_message'))->toBeNull();
});
