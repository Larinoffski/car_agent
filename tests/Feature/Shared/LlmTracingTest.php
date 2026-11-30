<?php

use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmPricing;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\LlmServerError;
use App\Shared\Llm\LlmTraceContext;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\TracingLlmClient;
use App\Shared\Llm\Usage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\AbstractLogger;

uses(RefreshDatabase::class);

final class TraceLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
}

function traceRequest(string $text = 'hi', string $model = 'm'): LlmRequest
{
    return new LlmRequest($model, 'system prompt text', [new Message(Role::User, [new TextBlock($text)])]);
}

function tracing(FakeLlmClient $inner, ?LlmTraceContext $context = null, ?TraceLogger $logger = null): TracingLlmClient
{
    return new TracingLlmClient(
        $inner,
        new LlmPricing(['m' => ['input' => 3_000_000, 'output' => 15_000_000]]),
        $context ?? new LlmTraceContext,
        $logger ?? new TraceLogger,
        'fake',
    );
}

/** @return array<string, mixed> */
function lastCall(): array
{
    return (array) DB::table('llm_calls')->orderByDesc('id')->firstOrFail();
}

it('writes one row for a call, with usage, cost, stop reason and the tools asked for', function () {
    $context = new LlmTraceContext;
    $context->requestId = 'req-1';
    $inner = (new FakeLlmClient)->push(new LlmResponse(
        [new TextBlock('thinking'), new ToolUseBlock('t1', 'search_listings', ['query' => 'suv']), new ToolUseBlock('t2', 'get_listing', ['id' => 1])],
        StopReason::ToolUse, new Usage(1200, 300), 'm',
    ));

    $response = tracing($inner, $context)->chat(traceRequest());

    $row = lastCall();
    expect($response->stopReason)->toBe(StopReason::ToolUse)
        ->and(DB::table('llm_calls')->count())->toBe(1)
        ->and($row['request_id'])->toBe('req-1')
        ->and($row['purpose'])->toBe('agent')
        ->and($row['provider'])->toBe('fake')
        ->and($row['model'])->toBe('m')
        ->and($row['is_fallback'])->toBeFalse()
        ->and($row['attempt'])->toBe(1)
        ->and($row['input_tokens'])->toBe(1200)
        ->and($row['output_tokens'])->toBe(300)
        ->and($row['cost_micros'])->toBe(8100)
        ->and($row['stop_reason'])->toBe('tool_use')
        ->and(json_decode((string) $row['tool_names'], true))->toBe(['search_listings', 'get_listing'])
        ->and($row['error_class'])->toBeNull()
        ->and($row['latency_ms'])->toBeGreaterThanOrEqual(0);
});

it('writes a row for a failed attempt, with a sanitised message, and rethrows the failure', function () {
    $context = new LlmTraceContext;
    $context->attempt = 2;
    $context->fallback = true;
    $inner = (new FakeLlmClient)->push(new LlmServerError('Overloaded while answering jane.doe@example.com'));

    expect(fn () => tracing($inner, $context)->chat(traceRequest('x', 'm')))->toThrow(LlmServerError::class);

    $row = lastCall();
    expect($row['error_class'])->toBe('LlmServerError')
        ->and($row['error_message'])->toContain('Overloaded')->not->toContain('jane.doe')
        ->and($row['stop_reason'])->toBeNull()
        ->and($row['attempt'])->toBe(2)
        ->and($row['is_fallback'])->toBeTrue()
        ->and($row['input_tokens'])->toBe(0)
        ->and($row['cost_micros'])->toBe(0);
});

it('never stores the prompt, the completion, the tool input or a contact detail', function () {
    $inner = (new FakeLlmClient)->push(new LlmResponse(
        [new TextBlock('Write to jane.doe@example.com'), new ToolUseBlock('t1', 'create_dealer_lead', ['email' => 'jane.doe@example.com'])],
        StopReason::ToolUse, new Usage(10, 5), 'm',
    ));

    tracing($inner)->chat(traceRequest('My email is jane.doe@example.com and my phone is 403 555 0199'));

    $stored = json_encode(lastCall(), JSON_THROW_ON_ERROR);
    expect($stored)->not->toContain('jane.doe')->not->toContain('555')->not->toContain('system prompt text')->not->toContain('Write to');
});

it('records the cost as unknown for a model without a price and warns once per request', function () {
    $context = new LlmTraceContext;
    $logger = new TraceLogger;
    $client = tracing(new FakeLlmClient, $context, $logger);

    $client->chat(traceRequest('a', 'unpriced'));
    $client->chat(traceRequest('b', 'unpriced'));

    $warnings = array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning');
    expect(DB::table('llm_calls')->whereNull('cost_micros')->count())->toBe(2)
        ->and($warnings)->toHaveCount(1)
        ->and(array_values($warnings)[0]['context']['model'])->toBe('unpriced');
});

it('does not fail the call when the trace row cannot be written, and logs it', function () {
    Schema::drop('llm_calls');
    $logger = new TraceLogger;

    $response = tracing((new FakeLlmClient)->push(new LlmResponse([new TextBlock('ok')], StopReason::EndTurn, new Usage(1, 1), 'm')), logger: $logger)->chat(traceRequest());

    $errors = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'error'));
    expect($response->content[0])->toBeInstanceOf(TextBlock::class)
        ->and($errors)->toHaveCount(1)
        ->and($errors[0]['message'])->toBe('The trace of a model call could not be written.')
        // The transaction of the test is still usable: the failed insert ran in a savepoint of its own.
        ->and(DB::selectOne('select 1 as one')->one)->toBe(1);
});

it('traces the client of the container, whichever provider is configured', function (string $provider, string $model) {
    config(['llm.provider' => $provider]);
    $request = traceRequest('suv', 'agent-model');

    app(LlmClient::class)->chat($request);

    $row = lastCall();
    expect($row['provider'])->toBe($provider)->and($row['model'])->toBe($model);
})->with([
    'the fake' => ['fake', 'agent-model'],
    'the rule-based stand-in' => ['rule_based', 'rule-based'],
]);

it('keeps no trace context between two requests of one process', function () {
    app(LlmTraceContext::class)->requestId = 'first';
    app(LlmTraceContext::class)->conversationId = 7;
    app(LlmTraceContext::class)->deadline = 5.0;

    // What Octane does after every request.
    app()->forgetScopedInstances();

    $next = app(LlmTraceContext::class);
    expect($next->requestId)->toBeNull()->and($next->conversationId)->toBeNull()->and($next->deadline)->toBeNull()->and($next->purpose)->toBe('agent');
});

it('records only the class of a failure that is not an LlmException, never its message', function () {
    $leak = 'POST https://api.example/v1/messages failed: {"text":"Anna Petrova, 12 Elm Street, anna.p@mail.example"}';
    $inner = (new FakeLlmClient)->push(new RuntimeException($leak));

    expect(fn () => tracing($inner)->chat(traceRequest()))->toThrow(RuntimeException::class);

    $row = lastCall();
    expect($row['error_class'])->toBe('RuntimeException')->and($row['error_message'])->toBeNull();
});

it('keeps at most 20 tool names, each cut to 64 characters', function () {
    $blocks = [];
    foreach (range(1, 30) as $i) {
        $blocks[] = new ToolUseBlock("t{$i}", $i === 1 ? str_repeat('x', 100) : "tool_{$i}", []);
    }
    $inner = (new FakeLlmClient)->push(new LlmResponse($blocks, StopReason::ToolUse, new Usage(1, 1), 'm'));

    tracing($inner)->chat(traceRequest());

    $names = json_decode((string) lastCall()['tool_names'], true);
    expect($names)->toHaveCount(20)->and($names[0])->toBe(str_repeat('x', 64))->and($names[19])->toBe('tool_20');
});
