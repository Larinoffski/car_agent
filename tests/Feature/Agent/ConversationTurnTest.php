<?php

use App\Modules\Agent\Conversation\ConversationNotFound;
use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\MessageCodec;
use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationMessage;
use App\Modules\Agent\Conversation\Models\ConversationToolCall;
use App\Modules\Agent\Conversation\Models\ConversationTurn;
use App\Modules\Agent\Loop\AgentLoop;
use App\Modules\Agent\Loop\AgentResult;
use App\Modules\Agent\Loop\StopCause;
use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\TextBlock;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConversationHelpers.php';

it('creates a conversation with an unguessable id and stores the turn', function () {
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(
        scriptedTool('t1', 'search_listings', ['query' => 'camry']),
        scriptedFinal('The Camry.', ['listing_ids' => [$listing->id], 'follow_up_questions' => ['Want to see more?']]),
    );

    $outcome = app(ConversationService::class)->turn(null, 'Find me a Camry', CHAT_READ_TOOLS);

    $conversation = Conversation::query()->where('public_id', $outcome->conversationId)->firstOrFail();
    $turn = $conversation->turns()->firstOrFail();

    expect(Str::isUuid($outcome->conversationId))->toBeTrue()
        ->and($outcome->result->stopCause)->toBe(StopCause::Completed)
        ->and($conversation->messages()->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4, 5])
        ->and($conversation->messages()->orderBy('position')->pluck('role')->all())->toBe(['user', 'assistant', 'user', 'assistant', 'user'])
        ->and($turn->position)->toBe(1)
        ->and($turn->user_message)->toBe('Find me a Camry')
        ->and($turn->stop_cause)->toBe(StopCause::Completed)
        ->and($turn->steps)->toBe(2)
        ->and($turn->input_tokens)->toBe(20)
        ->and($turn->output_tokens)->toBe(10)
        ->and($turn->answer)->toBe(['answer' => 'The Camry.', 'listing_ids' => [$listing->id], 'citations' => [], 'follow_up_questions' => ['Want to see more?']]);
});

it('stores the tool calls with what is needed to ground the next turn', function () {
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(
        scriptedTool('t1', 'search_listings', ['query' => 'camry']),
        scriptedTool('t2', 'get_listing', ['id' => 999999]),
        scriptedFinal('Done.', id: 'f1'),
    );

    $outcome = app(ConversationService::class)->turn(null, 'Find me a Camry', CHAT_READ_TOOLS);
    $calls = ConversationToolCall::query()->orderBy('position')->get();

    expect($calls)->toHaveCount(2)
        ->and($calls[0]->tool_use_id)->toBe('t1')
        ->and($calls[0]->name)->toBe('search_listings')
        ->and($calls[0]->input)->toBe(['query' => 'camry'])
        ->and($calls[0]->result_content)->toBe($outcome->result->toolCalls[0]->result->content)
        ->and($calls[0]->is_error)->toBeFalse()
        ->and($calls[0]->listing_ids)->toBe([$listing->id])
        ->and($calls[0]->citations)->toBe([])
        ->and($calls[0]->duration_ms)->toBeInt()
        ->and($calls[0]->position)->toBe(1)
        ->and($calls[1]->is_error)->toBeTrue()
        ->and($calls[1]->listing_ids)->toBe([])
        ->and($calls[0]->turn_id)->toBe($calls[1]->turn_id)
        ->and(ConversationTurn::query()->count())->toBe(1);
});

it('keeps the citations of a tool call in a form that rebuilds the Citation', function () {
    $document = agentDocument('Warranty: five years.', topic: DocumentTopic::Warranty);
    app(FakeLlmClient::class)->push(
        scriptedTool('t1', 'search_docs', ['question' => 'warranty five years']),
        scriptedFinal('Five years.', ['citations' => [['document_id' => $document->id, 'chunk_position' => 0]]]),
        scriptedFinal('Still five years.', ['citations' => [['document_id' => $document->id, 'chunk_position' => 0]]]),
    );
    $service = app(ConversationService::class);

    $first = $service->turn(null, 'How long is the warranty?', CHAT_READ_TOOLS);
    $second = $service->turn($first->conversationId, 'Are you sure?', CHAT_READ_TOOLS);

    expect($first->result->answer->citations)->toHaveCount(1)
        ->and($second->result->groundingViolations)->toBe([])
        ->and($second->result->answer->citations)->toEqual($first->result->answer->citations);
});

it('sends the stored transcript, then the new message, on the next turn', function () {
    agentListing(camry());
    $fake = app(FakeLlmClient::class)->push(
        scriptedTool('t1', 'search_listings', ['query' => 'camry']),
        scriptedFinal('The Camry.'),
        scriptedFinal('Anything else? No.', id: 'f2'),
    );
    $service = app(ConversationService::class);

    $first = $service->turn(null, 'Find me a Camry', CHAT_READ_TOOLS);
    $service->turn($first->conversationId, 'And a Civic?', CHAT_READ_TOOLS);

    expect($fake->requests()[2]->messages)->toEqual([...$first->result->transcript, new Message(Role::User, [new TextBlock('And a Civic?')])]);
});

it('lets the next turn name an id that an earlier turn returned, and strips it in another conversation', function () {
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(
        scriptedTool('t1', 'search_listings', ['query' => 'camry']),
        scriptedFinal('The Camry.', ['listing_ids' => [$listing->id]]),
        scriptedFinal('It is still the Camry.', ['listing_ids' => [$listing->id]], 'f2'),
        scriptedFinal('Another conversation.', ['listing_ids' => [$listing->id]], 'f3'),
    );
    $service = app(ConversationService::class);

    $first = $service->turn(null, 'Find me a Camry', CHAT_READ_TOOLS);
    $followUp = $service->turn($first->conversationId, 'Tell me again.', CHAT_READ_TOOLS);
    $stranger = $service->turn(null, 'Tell me about that one.', CHAT_READ_TOOLS);

    expect($followUp->result->answer->listingIds)->toBe([$listing->id])
        ->and($followUp->result->groundingViolations)->toBe([])
        ->and($stranger->result->answer->listingIds)->toBe([])
        ->and($stranger->result->groundingViolations)->toHaveCount(1);
});

it('stores a failed run with its stop cause', function () {
    app()->instance(LlmClient::class, new class implements LlmClient
    {
        public function chat(LlmRequest $request): LlmResponse
        {
            throw new RuntimeException('provider down');
        }
    });

    $outcome = app(ConversationService::class)->turn(null, 'Hello', CHAT_READ_TOOLS);
    $turn = ConversationTurn::query()->firstOrFail();

    expect($outcome->result->stopCause)->toBe(StopCause::ProviderError)
        ->and($turn->stop_cause)->toBe(StopCause::ProviderError)
        ->and($turn->answer['answer'])->toBe(AgentLoop::FALLBACK_ANSWER)
        ->and(ConversationMessage::query()->count())->toBe(1)
        ->and(ConversationMessage::query()->firstOrFail()->role)->toBe('user');
});

it('does not know an id that is unknown or not a UUID, and creates nothing for it', function (string $id) {
    expect(fn () => app(ConversationService::class)->turn($id, 'Hello', CHAT_READ_TOOLS))->toThrow(ConversationNotFound::class)
        ->and(Conversation::query()->count())->toBe(0)
        ->and(ConversationTurn::query()->count())->toBe(0);
})->with(['not a uuid' => 'abc', 'a uuid nobody has' => '3f2b8c4e-7a61-4d0b-9c55-0a1e2d3c4b5a']);

it('stores nothing of a turn when storing any part of it fails', function () {
    app(FakeLlmClient::class)->push(scriptedTool('t1', 'search_listings', ['query' => 'camry']), scriptedFinal('Done.'));
    $inserted = 0;
    ConversationMessage::creating(function () use (&$inserted) {
        if (++$inserted === 3) {
            throw new RuntimeException('disk full');
        }
    });

    expect(fn () => app(ConversationService::class)->turn(null, 'Find me a Camry', CHAT_READ_TOOLS))->toThrow(RuntimeException::class, 'disk full')
        ->and(ConversationTurn::query()->count())->toBe(0)
        ->and(ConversationMessage::query()->count())->toBe(0)
        ->and(ConversationToolCall::query()->count())->toBe(0)
        // The empty conversation of the first transaction stays (its id was never returned), and it is not busy.
        ->and(Conversation::query()->whereNotNull('busy_token')->count())->toBe(0);
});

it('gives the model only the most recent messages that fit the history budget', function () {
    $fake = app(FakeLlmClient::class)->push(scriptedText('answer one'), scriptedText('answer two'), scriptedText('answer three'), scriptedText('answer four'));
    $service = app(ConversationService::class);
    $first = $service->turn(null, 'question one', []);
    $service->turn($first->conversationId, 'question two', []);
    $third = $service->turn($first->conversationId, 'question three', []);
    $sizeOf = static fn (AgentResult $result): int => array_sum(array_map(static fn (Message $m): int => strlen(MessageCodec::encode($m)), $result->transcript));

    config(['agent.chat.history_max_chars' => $sizeOf($third->result)]);
    $fourth = $service->turn($first->conversationId, 'question four', []);

    expect($fake->requests()[3]->messages)->toEqual([...$third->result->transcript, new Message(Role::User, [new TextBlock('question four')])]);

    config(['agent.chat.history_max_chars' => $sizeOf($fourth->result) - 1]);
    $fake->push(scriptedText('answer five'));
    $service->turn($first->conversationId, 'question five', []);

    expect($fake->requests()[4]->messages)->toEqual([new Message(Role::User, [new TextBlock('question five')])]);
});
