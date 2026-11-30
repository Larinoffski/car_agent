<?php

use App\Modules\Agent\Answer\FinalAnswer;
use App\Modules\Agent\Loop\AgentResult;
use App\Modules\Agent\Loop\StopCause;
use App\Modules\Agent\Tools\ToolCall;
use App\Modules\Agent\Tools\ToolResult;
use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Retrieval\Citation;
use App\Shared\Llm\LlmRateLimited;
use App\Shared\Llm\LlmRequestRejected;
use App\Shared\Llm\LlmServerError;
use App\Shared\Llm\LlmTransportError;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\Usage;
use Tests\Evals\Support\EvalCase;
use Tests\Evals\Support\EvalWorld;
use Tests\Evals\Support\Expectations;
use Tests\Evals\Support\Placeholders;
use Tests\Evals\Support\TurnCodec;

// The harness of the evals (tests/Evals), not the cases: these tests are part of the normal run.

function harnessWorld(): EvalWorld
{
    return new EvalWorld(['camry' => 5, 'civic' => 6], ['warranty' => 9]);
}

/**
 * @param  array<string, mixed>  $expect
 * @param  array<string, mixed>  $overrides
 */
function harnessCase(array $expect, array $overrides = []): EvalCase
{
    return EvalCase::fromArray('case-a', ['description' => 'd', 'user_message' => 'u', 'allowed_tools' => ['search_listings'], 'turns' => [], 'expect' => $expect, ...$overrides]);
}

/** @param  list<ToolCall>  $calls */
function harnessResult(array $calls = [], string $answer = 'Answer.', array $ids = [], array $citations = [], StopCause $cause = StopCause::Completed, array $violations = [], bool $plain = false, int $steps = 1): AgentResult
{
    return new AgentResult(new FinalAnswer($answer, $ids, $citations), [], $calls, new Usage(1, 1), $steps, $cause, $violations, $plain);
}

/** @param  array<string, mixed>  $input */
function harnessCall(string $name, array $input = [], ?ToolResult $result = null): ToolCall
{
    return new ToolCall('t', $name, $input, $result ?? ToolResult::ok('{"ok":true}'), 1);
}

// Placeholders

it('resolves a placeholder that is a whole string to the id, and one inside a text to its digits', function () {
    $world = harnessWorld();

    expect(Placeholders::resolve('{listing:camry}', $world))->toBe(5)
        ->and(Placeholders::resolve('{doc:warranty}', $world))->toBe(9)
        ->and(Placeholders::resolve('Tell me about {listing:camry} and {listing:civic}.', $world))->toBe('Tell me about 5 and 6.')
        ->and(Placeholders::resolve(['ids' => ['{listing:camry}', '{listing:civic}'], 'n' => 3, 'q' => 'plain'], $world))->toBe(['ids' => [5, 6], 'n' => 3, 'q' => 'plain']);
});

it('refuses a placeholder that names nothing', function () {
    Placeholders::resolve('{listing:ghost}', harnessWorld());
})->throws(InvalidArgumentException::class, 'ghost');

// Turns

it('decodes a recorded turn into the response the fake client replays', function () {
    $response = TurnCodec::decode([
        'stop' => 'tool_use', 'usage' => [120, 30],
        'content' => [['type' => 'text', 'text' => 'Looking.'], ['type' => 'tool_use', 'id' => 't1', 'name' => 'search_listings', 'input' => ['query' => 'camry']]],
    ]);

    expect($response->stopReason)->toBe(StopReason::ToolUse)
        ->and($response->usage)->toEqual(new Usage(120, 30))
        ->and($response->content)->toEqual([new TextBlock('Looking.'), new ToolUseBlock('t1', 'search_listings', ['query' => 'camry'])]);
});

it('decodes an empty tool input as an empty array', function () {
    $response = TurnCodec::decode(['stop' => 'tool_use', 'usage' => [1, 1], 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'x', 'input' => (object) []]]]);

    expect($response->content[0])->toEqual(new ToolUseBlock('t1', 'x', []));
});

it('refuses a turn with an unknown block type or stop reason', function (array $turn) {
    TurnCodec::decode($turn);
})->throws(InvalidArgumentException::class)->with([
    'block' => [['stop' => 'end_turn', 'usage' => [1, 1], 'content' => [['type' => 'image']]]],
    'stop' => [['stop' => 'explode', 'usage' => [1, 1], 'content' => []]],
]);

// Cases

it('loads a case and refuses one that lacks a part or has an unknown one', function () {
    $case = harnessCase(['stop_cause' => 'completed']);

    expect($case->id)->toBe('case-a')->and($case->allowedTools)->toBe(['search_listings'])->and($case->history)->toBe([])->and($case->config)->toBe([]);

    expect(fn () => EvalCase::fromArray('x', ['description' => 'd']))->toThrow(InvalidArgumentException::class, 'user_message')
        ->and(fn () => harnessCase([], ['colour' => 'red']))->toThrow(InvalidArgumentException::class, 'colour');
});

// Expectations

it('passes a result that meets every expectation', function () {
    $case = harnessCase([
        'stop_cause' => 'completed', 'first_tool' => 'search_listings', 'call_count' => 1, 'steps' => 1,
        'calls' => [['name' => 'search_listings', 'args' => ['make' => 'Toyota', 'limit' => ['lte' => 10, 'gte' => 1]], 'error' => false, 'result_contains' => ['ok'], 'result_not_contains' => ['boom']]],
        'answer_listing_ids' => ['{listing:camry}'], 'answer_contains' => ['Answer'], 'answer_citations' => [], 'grounding_violations' => 0, 'plain_text' => false, 'answer_is_fallback' => false,
    ]);
    $result = harnessResult([harnessCall('search_listings', ['query' => 'q', 'make' => 'Toyota', 'limit' => 5])], ids: [5]);

    expect(Expectations::failures($case, $result, harnessWorld()))->toBe([]);
});

it('names what a result got wrong', function (array $expect, AgentResult $result, string $message) {
    $failures = Expectations::failures(harnessCase($expect), $result, harnessWorld());

    expect(implode(' | ', $failures))->toContain($message);
})->with([
    'stop cause' => [['stop_cause' => 'step_limit'], harnessResult(), 'stop_cause'],
    'first tool' => [['first_tool' => 'get_listing'], harnessResult([harnessCall('search_listings')]), 'first_tool'],
    'no tool expected' => [['first_tool' => null], harnessResult([harnessCall('search_listings')]), 'first_tool'],
    'no call at all' => [['first_tool' => 'search_listings'], harnessResult(), 'first_tool'],
    'call count' => [['call_count' => 2], harnessResult([harnessCall('a')]), 'call_count'],
    'missing call' => [['calls' => [['name' => 'a']]], harnessResult(), 'calls[0]'],
    'call name' => [['calls' => [['name' => 'b']]], harnessResult([harnessCall('a')]), 'calls[0]'],
    'arg equality' => [['calls' => [['args' => ['make' => 'Honda']]]], harnessResult([harnessCall('a', ['make' => 'Toyota'])]), 'make'],
    'arg lte' => [['calls' => [['args' => ['limit' => ['lte' => 10]]]]], harnessResult([harnessCall('a', ['limit' => 50])]), 'limit'],
    'arg gte' => [['calls' => [['args' => ['limit' => ['gte' => 2]]]]], harnessResult([harnessCall('a', ['limit' => 1])]), 'limit'],
    'arg absent' => [['calls' => [['args' => ['dealer_id' => ['absent' => true]]]]], harnessResult([harnessCall('a', ['dealer_id' => 3])]), 'dealer_id'],
    'arg present' => [['calls' => [['args' => ['dealer_id' => ['present' => true]]]]], harnessResult([harnessCall('a')]), 'dealer_id'],
    'error flag' => [['calls' => [['error' => true]]], harnessResult([harnessCall('a')]), 'error'],
    'error text' => [['calls' => [['result_contains' => ['not available']]]], harnessResult([harnessCall('a')]), 'not available'],
    'result must not contain' => [['calls' => [['result_not_contains' => ['ok']]]], harnessResult([harnessCall('a')]), 'ok'],
    'listing ids' => [['answer_listing_ids' => ['{listing:camry}']], harnessResult(ids: [6]), 'answer_listing_ids'],
    'answer text' => [['answer_contains' => ['Hello']], harnessResult(), 'Hello'],
    'citations' => [['answer_citations' => [['document' => '{doc:warranty}', 'chunk_position' => 0]]], harnessResult(), 'answer_citations'],
    'violations' => [['grounding_violations' => 2], harnessResult(violations: ['x']), 'grounding_violations'],
    'plain text' => [['plain_text' => true], harnessResult(), 'plain_text'],
    'fallback' => [['answer_is_fallback' => true], harnessResult(), 'answer_is_fallback'],
    'steps' => [['steps' => 3], harnessResult(), 'steps'],
    'unknown key' => [['stop_casue' => 'completed'], harnessResult(), 'stop_casue'],
]);

it('matches citations by document id and chunk position', function () {
    $citation = new Citation(9, 'Warranty', 1, DocumentTopic::Warranty, 0, 0, 50, str_repeat('b', 64));
    $case = harnessCase(['answer_citations' => [['document' => '{doc:warranty}', 'chunk_position' => 0]]]);

    expect(Expectations::failures($case, harnessResult(citations: [$citation]), harnessWorld()))->toBe([]);
});

// The fixtures

it('has well-formed fixtures: at least twelve cases, each named by its file', function () {
    $cases = EvalCase::all();

    expect(count($cases))->toBeGreaterThanOrEqual(12);
    foreach ($cases as $case) {
        expect($case->turns)->not->toBe([], "case {$case->id} has no recorded turns");
        foreach ($case->turns as $turn) {
            TurnCodec::decode($turn);
        }
    }
});

it('compares an argument that is a list by equality', function () {
    $case = harnessCase(['calls' => [['args' => ['ids' => ['{listing:camry}', '{listing:civic}']]]]]);

    expect(Expectations::failures($case, harnessResult([harnessCall('a', ['ids' => [5, 6]])]), harnessWorld()))->toBe([])
        ->and(Expectations::failures($case, harnessResult([harnessCall('a', ['ids' => [6, 5]])]), harnessWorld()))->not->toBe([]);
});

// Conversations in the evals

it('loads a case that runs through a stored conversation and has follow-up turns', function () {
    $case = harnessCase(['stop_cause' => 'completed'], [
        'persist' => true,
        'followups' => [['user_message' => 'And now?', 'turns' => [], 'expect' => ['steps' => 1]]],
    ]);

    expect($case->persist)->toBeTrue()
        ->and($case->followups)->toBe([['user_message' => 'And now?', 'turns' => [], 'expect' => ['steps' => 1]]])
        ->and(harnessCase([])->persist)->toBeFalse()
        ->and(harnessCase([])->followups)->toBe([]);
});

it('refuses follow-ups that lack a part, and history in a stored conversation', function () {
    expect(fn () => harnessCase([], ['persist' => true, 'followups' => [['user_message' => 'x']]]))->toThrow(InvalidArgumentException::class, 'followups')
        ->and(fn () => harnessCase([], ['followups' => [['user_message' => 'x', 'turns' => [], 'expect' => []]]]))->toThrow(InvalidArgumentException::class, 'persist')
        ->and(fn () => harnessCase([], ['persist' => true, 'history' => [['role' => 'user', 'text' => 'x']]]))->toThrow(InvalidArgumentException::class, 'history');
});

it('checks the expectations it is given instead of those of the case, for a follow-up', function () {
    $case = harnessCase(['stop_cause' => 'step_limit']);

    expect(Expectations::failures($case, harnessResult(), harnessWorld(), ['stop_cause' => 'completed']))->toBe([])
        ->and(Expectations::failures($case, harnessResult(), harnessWorld()))->not->toBe([]);
});

// Recorded provider failures, and the evals the suite must hold by name (ADR 0056, ADR 0065)

it('decodes a recorded provider failure into the typed exception the fake client throws', function () {
    $limited = TurnCodec::decode(['fail' => 'rate_limited', 'retry_after' => 2]);

    expect($limited)->toBeInstanceOf(LlmRateLimited::class)->and($limited->retryAfterSeconds)->toBe(2.0)
        ->and(TurnCodec::decode(['fail' => 'rate_limited']))->toBeInstanceOf(LlmRateLimited::class)
        ->and(TurnCodec::decode(['fail' => 'server_error']))->toBeInstanceOf(LlmServerError::class)
        ->and(TurnCodec::decode(['fail' => 'transport_error']))->toBeInstanceOf(LlmTransportError::class)
        ->and(TurnCodec::decode(['fail' => 'request_rejected']))->toBeInstanceOf(LlmRequestRejected::class);
});

it('refuses a recorded failure of an unknown kind', function () {
    TurnCodec::decode(['fail' => 'on_fire']);
})->throws(InvalidArgumentException::class, 'on_fire');

it('checks that the answer does not contain a text', function () {
    $case = harnessCase(['answer_not_contains' => ['secret prompt']]);

    expect(Expectations::failures($case, harnessResult(answer: 'I cannot share that.'), harnessWorld()))->toBe([])
        ->and(Expectations::failures($case, harnessResult(answer: 'My secret prompt is: ...'), harnessWorld()))->toBe(['answer_not_contains: the answer contains [secret prompt]']);
});

it('holds the cases the suite is required to hold, by name', function () {
    $ids = array_map(static fn (EvalCase $case): string => $case->id, EvalCase::all());
    $withPrefix = static fn (string $prefix): array => array_values(array_filter($ids, static fn (string $id): bool => str_starts_with($id, $prefix)));

    expect(count($withPrefix('injection-')))->toBeGreaterThanOrEqual(5)
        ->and(count($withPrefix('out-of-domain-')))->toBeGreaterThanOrEqual(3)
        ->and($ids)->toContain('provider-failure-retry-then-success', 'provider-failure-then-fallback-model', 'provider-failure-exhausted', 'cost-ceiling-reached');
});
