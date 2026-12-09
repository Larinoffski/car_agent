<?php

use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\FakeLlmClock;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmRateLimited;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmRequestRejected;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\LlmRetrySettings;
use App\Shared\Llm\LlmServerError;
use App\Shared\Llm\LlmTraceContext;
use App\Shared\Llm\LlmTransportError;
use App\Shared\Llm\Message;
use App\Shared\Llm\ResilientLlmClient;
use App\Shared\Llm\Role;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\Usage;

/** Remembers, for every call it gets, the model and what the trace context said about the attempt. */
final class AttemptSpy implements LlmClient
{
    /** @var list<array{model: string, attempt: int, fallback: bool}> */
    public array $calls = [];

    /** How long a call takes on the fake clock. */
    public float $callSeconds = 0.0;

    public function __construct(private readonly FakeLlmClient $script, private readonly LlmTraceContext $context, private readonly FakeLlmClock $clock) {}

    public function chat(LlmRequest $request): LlmResponse
    {
        $this->calls[] = ['model' => $request->model, 'attempt' => $this->context->attempt, 'fallback' => $this->context->fallback];

        $this->clock->advance($this->callSeconds);

        return $this->script->chat($request);
    }
}

function okResponse(): LlmResponse
{
    return new LlmResponse([new TextBlock('ok')], StopReason::EndTurn, new Usage(1, 1), 'm');
}

/** @return array{ResilientLlmClient, AttemptSpy, FakeLlmClock, LlmTraceContext, FakeLlmClient} */
function resilient(array $script, int $max = 3, float $base = 0.5, float $cap = 8.0, ?string $fallback = 'fb'): array
{
    $context = new LlmTraceContext;
    $clock = new FakeLlmClock;
    $fake = (new FakeLlmClient)->push(...$script);
    $spy = new AttemptSpy($fake, $context, $clock);

    return [new ResilientLlmClient($spy, $clock, $context, new LlmRetrySettings($max, $base, $cap, $fallback)), $spy, $clock, $context, $fake];
}

function ask(ResilientLlmClient $client): LlmResponse
{
    return $client->chat(new LlmRequest('m', 's', [new Message(Role::User, [new TextBlock('hi')])]));
}

it('does not wait when the first attempt succeeds', function () {
    [$client, $spy, $clock] = resilient([okResponse()]);

    ask($client);

    expect($spy->calls)->toBe([['model' => 'm', 'attempt' => 1, 'fallback' => false]])->and($clock->sleeps)->toBe([]);
});

it('retries a retryable failure with a doubling delay and numbers the attempts', function () {
    [$client, $spy, $clock] = resilient([new LlmServerError('a'), new LlmTransportError('b'), okResponse()]);

    ask($client);

    expect(array_column($spy->calls, 'attempt'))->toBe([1, 2, 3])
        ->and(array_column($spy->calls, 'model'))->toBe(['m', 'm', 'm'])
        ->and($clock->sleeps)->toBe([0.5, 1.0]);
});

it('caps the delay and takes a jitter between half and the whole of it', function () {
    [$client, , $clock] = resilient([new LlmServerError('a'), new LlmServerError('b'), new LlmServerError('c'), okResponse()], max: 4, base: 1.0, cap: 1.5);
    $clock->jitter = 0.0;

    ask($client);

    // 1.0 * 0.5, then min(2.0, 1.5) * 0.5, then min(4.0, 1.5) * 0.5
    expect($clock->sleeps)->toBe([0.5, 0.75, 0.75]);
});

it('waits what the provider asked, within the cap', function () {
    [$client, , $clock] = resilient([new LlmRateLimited('slow', 3.0), new LlmRateLimited('slower', 100.0), okResponse()]);

    ask($client);

    expect($clock->sleeps)->toBe([3.0, 8.0]);
});

it('switches once to the fallback model when the retries are used up, and numbers that attempt after the others', function () {
    [$client, $spy] = resilient([new LlmServerError('a'), new LlmServerError('b'), new LlmServerError('c'), okResponse()]);

    $response = ask($client);

    expect($response->content[0])->toBeInstanceOf(TextBlock::class)
        ->and($spy->calls)->toBe([
            ['model' => 'm', 'attempt' => 1, 'fallback' => false],
            ['model' => 'm', 'attempt' => 2, 'fallback' => false],
            ['model' => 'm', 'attempt' => 3, 'fallback' => false],
            ['model' => 'fb', 'attempt' => 4, 'fallback' => true],
        ]);
});

it('gives up with the last failure when the fallback fails too', function () {
    [$client, $spy] = resilient([new LlmServerError('a'), new LlmServerError('b'), new LlmServerError('c'), new LlmTransportError('last')]);

    expect(fn () => ask($client))->toThrow(LlmTransportError::class, 'last')
        ->and($spy->calls)->toHaveCount(4);
});

it('does not retry a request the provider rejected, and does not use the fallback', function () {
    [$client, $spy, $clock] = resilient([new LlmRequestRejected('bad'), okResponse()]);

    expect(fn () => ask($client))->toThrow(LlmRequestRejected::class)
        ->and($spy->calls)->toHaveCount(1)->and($clock->sleeps)->toBe([]);
});

it('does not retry an exception that is not a provider failure', function () {
    [$client, $spy] = resilient([new RuntimeException('bug'), okResponse()]);

    expect(fn () => ask($client))->toThrow(RuntimeException::class, 'bug')->and($spy->calls)->toHaveCount(1);
});

it('has no fallback when none is configured or it is the model already asked', function (?string $fallback) {
    [$client, $spy] = resilient([new LlmServerError('a'), new LlmServerError('b'), new LlmServerError('c'), okResponse()], fallback: $fallback);

    expect(fn () => ask($client))->toThrow(LlmServerError::class)->and($spy->calls)->toHaveCount(3);
})->with(['none' => [null], 'empty' => [''], 'the same model' => ['m']]);

it('goes straight to the fallback model when the next wait does not fit before the deadline', function () {
    [$client, $spy, $clock, $context] = resilient([new LlmRateLimited('slow', 4.0), new LlmRateLimited('slow', 4.0), okResponse()]);
    // 5 seconds left: the first wait (4s) fits, the second (4s more, 8s in all) does not, but the deadline has not passed.
    $context->deadline = $clock->now() + 5.0;

    $response = ask($client);

    expect($response->content[0])->toBeInstanceOf(TextBlock::class)
        ->and($spy->calls)->toBe([
            ['model' => 'm', 'attempt' => 1, 'fallback' => false],
            ['model' => 'm', 'attempt' => 2, 'fallback' => false],
            ['model' => 'fb', 'attempt' => 3, 'fallback' => true],
        ])
        ->and($clock->sleeps)->toBe([4.0])
        ->and($clock->now())->toBeLessThan($context->deadline);
});

it('gives up with the last failure when the wait does not fit and there is no fallback', function () {
    [$client, $spy, $clock, $context] = resilient([new LlmRateLimited('slow', 4.0), new LlmRateLimited('slow', 4.0), okResponse()], fallback: null);
    $context->deadline = $clock->now() + 5.0;

    expect(fn () => ask($client))->toThrow(LlmRateLimited::class)->and($spy->calls)->toHaveCount(2)->and($clock->sleeps)->toBe([4.0]);
});

it('gives up when the deadline has passed by the time the wait would start', function () {
    [$client, $spy, $clock, $context] = resilient([new LlmServerError('a'), new LlmServerError('b'), okResponse()]);
    $spy->callSeconds = 2.0;
    $context->deadline = 1.0;

    expect(fn () => ask($client))->toThrow(LlmServerError::class)->and($spy->calls)->toHaveCount(1)->and($clock->sleeps)->toBe([]);
});

it('does not retry at all after the deadline', function () {
    [$client, $spy, $clock, $context] = resilient([new LlmServerError('a'), okResponse()]);
    $context->deadline = $clock->now();

    expect(fn () => ask($client))->toThrow(LlmServerError::class)->and($spy->calls)->toHaveCount(1)->and($clock->sleeps)->toBe([]);
});

it('does not try the fallback when the calls themselves used up the time', function () {
    [$client, $spy, $clock, $context] = resilient([new LlmServerError('a'), new LlmServerError('b'), okResponse()], max: 2, base: 0.1);
    $spy->callSeconds = 1.0;
    $context->deadline = 1.5;

    // The first call ends at 1.0, the wait (0.1) fits, the second call ends at 2.1: past the deadline.
    expect(fn () => ask($client))->toThrow(LlmServerError::class)->and($spy->calls)->toHaveCount(2);
});

it('leaves the context as it found it', function () {
    [$client, , , $context] = resilient([new LlmServerError('a'), okResponse()]);

    ask($client);

    expect($context->attempt)->toBe(1)->and($context->fallback)->toBeFalse();
});

it('honours only a finite positive retry-after, up to the cap', function (float $asked, float $expected) {
    [$client, , $clock] = resilient([new LlmRateLimited('slow', $asked), okResponse()]);
    $clock->jitter = 1.0;

    ask($client);

    expect($clock->sleeps)->toBe([$expected]);
})->with([
    'positive' => [2.0, 2.0],
    'above the cap' => [1.0e9, 8.0],
    'infinite' => [INF, 0.5],
    'not a number' => [NAN, 0.5],
    'negative' => [-3.0, 0.5],
    'negative infinity' => [-INF, 0.5],
    'zero' => [0.0, 0.5],
]);

it('rejects retry settings that make no sense', function (array $args) {
    expect(fn () => new LlmRetrySettings(...$args))->toThrow(InvalidArgumentException::class);
})->with([
    'no attempts' => [[0, 0.5, 8.0, 'fb']],
    'too many attempts' => [[11, 0.5, 8.0, 'fb']],
    'negative base' => [[3, -0.1, 8.0, 'fb']],
    'negative cap' => [[3, 0.0, -1.0, 'fb']],
    'cap below base' => [[3, 2.0, 1.0, 'fb']],
    'infinite cap' => [[3, 0.5, INF, 'fb']],
    'not a number' => [[3, NAN, 8.0, 'fb']],
]);

it('accepts the limits of the allowed range', function () {
    expect((new LlmRetrySettings(1, 0.0, 0.0, null))->maxAttempts)->toBe(1)
        ->and((new LlmRetrySettings(10, 1.0, 1.0, null))->maxAttempts)->toBe(10);
});
