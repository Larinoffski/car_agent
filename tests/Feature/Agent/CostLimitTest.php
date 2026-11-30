<?php

use App\Modules\Agent\Conversation\ConversationCostLimitReached;
use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationTurn;
use App\Modules\Agent\Loop\AgentLoop;
use App\Modules\Agent\Loop\StopCause;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmRequestRejected;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\LlmServerError;
use App\Shared\Llm\LlmTraceContext;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\Usage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConversationHelpers.php';
require_once __DIR__.'/../Shared/LogCapture.php';

// The prices of config/llm.php are placeholders. A call of the scripted helpers (10 input, 5 output tokens, the model
// `fake-model`) costs 10 * 3 + 5 * 15 = 105 micro-units.

function traceRowsOf(Conversation $conversation): Collection
{
    return DB::table('llm_calls')->where('conversation_id', $conversation->id)->orderBy('id')->get();
}

function seedSpend(Conversation $conversation, ?int $costMicros, int $tokens = 0): void
{
    DB::table('llm_calls')->insert([
        'conversation_id' => $conversation->id, 'purpose' => 'agent', 'provider' => 'fake', 'model' => 'm', 'attempt' => 1,
        'input_tokens' => $tokens, 'output_tokens' => 0, 'cost_micros' => $costMicros, 'latency_ms' => 1,
    ]);
}

it('stamps every trace row with the conversation and the position of the turn', function () {
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(scriptedTool('t1', 'search_listings', ['query' => 'camry']), scriptedFinal('One.', ['listing_ids' => [$listing->id]]), scriptedFinal('Two.'));

    $first = app(ConversationService::class)->turn(null, 'Find a Camry', CHAT_READ_TOOLS);
    app(ConversationService::class)->turn($first->conversationId, 'And?', CHAT_READ_TOOLS);

    $conversation = Conversation::query()->where('public_id', $first->conversationId)->firstOrFail();
    expect(traceRowsOf($conversation)->pluck('turn_position')->all())->toBe([1, 1, 2])
        ->and(app(LlmTraceContext::class)->conversationId)->toBeNull();
});

it('stamps the rows of a chat request with its X-Request-Id', function () {
    app(FakeLlmClient::class)->push(scriptedFinal('Hello.'));

    $this->postJson('/api/v1/chat', ['message' => 'hi'], ['X-Request-Id' => 'rid-77'])->assertOk()->assertHeader('X-Request-Id', 'rid-77');

    expect(DB::table('llm_calls')->pluck('request_id')->all())->toBe(['rid-77']);
});

it('refuses a turn of a conversation that is at the cost ceiling, before any model call', function () {
    config(['llm.limits.conversation_cost_micros' => 1000]);
    app(FakeLlmClient::class)->push(scriptedFinal('First.'));
    $id = $this->postJson('/api/v1/chat', ['message' => 'hi'])->assertOk()->json('conversation_id');
    $conversation = Conversation::byPublicId($id);
    seedSpend($conversation, 1000);
    $before = DB::table('llm_calls')->count();

    $this->postJson('/api/v1/chat', ['message' => 'more', 'conversation_id' => $id])
        ->assertForbidden()
        ->assertJsonPath('code', 'conversation_cost_limit')
        ->assertJsonStructure(['message', 'code'])
        ->assertValidResponse(403);

    expect(DB::table('llm_calls')->count())->toBe($before)
        ->and($conversation->fresh()?->isBusy())->toBeFalse()
        ->and($conversation->turns()->count())->toBe(1);
});

it('lets a turn start below the ceiling', function () {
    config(['llm.limits.conversation_cost_micros' => 1000]);
    app(FakeLlmClient::class)->push(scriptedFinal('First.'), scriptedFinal('Second.'));
    $first = app(ConversationService::class)->turn(null, 'hi', CHAT_READ_TOOLS);
    seedSpend(Conversation::byPublicId($first->conversationId), 894);

    $second = app(ConversationService::class)->turn($first->conversationId, 'more', CHAT_READ_TOOLS);

    expect($second->result->stopCause)->toBe(StopCause::Completed);
});

it('ends a run that crosses the ceiling with the cost_limit cause and the fallback answer', function () {
    config(['llm.limits.conversation_cost_micros' => 200]);
    $listing = agentListing(camry());
    app(FakeLlmClient::class)->push(
        scriptedTool('t1', 'search_listings', ['query' => 'camry']),
        scriptedTool('t2', 'search_listings', ['query' => 'camry']),
        scriptedFinal('Never reached.', ['listing_ids' => [$listing->id]]),
    );

    $outcome = app(ConversationService::class)->turn(null, 'Find a Camry', CHAT_READ_TOOLS);

    $turn = ConversationTurn::query()->firstOrFail();
    expect($outcome->result->stopCause)->toBe(StopCause::CostLimit)
        ->and(AgentLoop::isFallbackAnswer($outcome->result->answer->answer))->toBeTrue()
        // 105 after the first call, 210 after the second: the run stops there, the third call is never made.
        ->and($outcome->result->steps)->toBe(2)
        ->and($turn->stop_cause)->toBe(StopCause::CostLimit);
});

it('counts a call without a price by tokens, against its own ceiling', function () {
    config(['llm.limits.conversation_unpriced_tokens' => 100]);
    $tool = static fn (int $in, int $out): LlmResponse => new LlmResponse([new ToolUseBlock('t', 'search_listings', ['query' => 'x'])], StopReason::ToolUse, new Usage($in, $out), 'mystery-model');
    app(FakeLlmClient::class)->push($tool(80, 40), scriptedFinal('Never reached.'));

    $outcome = app(ConversationService::class)->turn(null, 'Find something', CHAT_READ_TOOLS);

    $rows = DB::table('llm_calls')->get();
    expect($rows->pluck('cost_micros')->all())->toBe([null])
        ->and($outcome->result->stopCause)->toBe(StopCause::CostLimit);
});

it('refuses a turn when the calls without a price of the conversation reached their token ceiling', function () {
    config(['llm.limits.conversation_unpriced_tokens' => 100]);
    app(FakeLlmClient::class)->push(scriptedFinal('First.'));
    $first = app(ConversationService::class)->turn(null, 'hi', CHAT_READ_TOOLS);
    seedSpend(Conversation::byPublicId($first->conversationId), null, 100);

    expect(fn () => app(ConversationService::class)->turn($first->conversationId, 'more', CHAT_READ_TOOLS))->toThrow(ConversationCostLimitReached::class);
});

it('keeps the cost of a run that ends in a provider error', function () {
    app(FakeLlmClient::class)->push(scriptedTool('t1', 'search_listings', ['query' => 'camry']), new LlmRequestRejected('bad request'));

    $outcome = app(ConversationService::class)->turn(null, 'Find a Camry', CHAT_READ_TOOLS);

    $rows = traceRowsOf(Conversation::query()->firstOrFail());
    expect($outcome->result->stopCause)->toBe(StopCause::ProviderError)
        ->and($rows->pluck('cost_micros')->all())->toBe([105, 0])
        ->and($rows->pluck('error_class')->all())->toBe([null, 'LlmRequestRejected']);
});

it('keeps every attempt of a run whose provider kept failing', function () {
    app(FakeLlmClient::class)->push(...array_fill(0, 4, new LlmServerError('down')));

    $outcome = app(ConversationService::class)->turn(null, 'Find a Camry', CHAT_READ_TOOLS);

    expect($outcome->result->stopCause)->toBe(StopCause::ProviderError)
        ->and(DB::table('llm_calls')->where('error_class', 'LlmServerError')->count())->toBe(4)
        ->and(DB::table('llm_calls')->where('is_fallback', true)->count())->toBe(1);
});

it('keeps the cost of a run that threw', function () {
    app(FakeLlmClient::class)->push(scriptedTool('t1', 'search_listings', ['query' => 'camry']), scriptedFinal('x'));
    // The run is over and paid for when storing the turn fails: the exception reaches the caller.
    ConversationTurn::creating(static function (): never {
        throw new RuntimeException('storing failed');
    });
    $thrown = null;
    try {
        app(ConversationService::class)->turn(null, 'Find a Camry', CHAT_READ_TOOLS);
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and(DB::table('llm_calls')->count())->toBe(2)
        ->and((int) DB::table('llm_calls')->sum('cost_micros'))->toBe(210);
});

it('does not report the refusal as an error: it is an expected 403', function () {
    config(['llm.limits.conversation_cost_micros' => 1000]);
    app(FakeLlmClient::class)->push(scriptedFinal('First.'));
    $id = $this->postJson('/api/v1/chat', ['message' => 'hi'])->assertOk()->json('conversation_id');
    seedSpend(Conversation::byPublicId($id), 1000);
    $log = captureLog();

    $this->postJson('/api/v1/chat', ['message' => 'more', 'conversation_id' => $id])->assertForbidden();

    expect((string) file_get_contents($log))->not->toContain('ConversationCostLimitReached')->not->toContain('cost limit');
});
