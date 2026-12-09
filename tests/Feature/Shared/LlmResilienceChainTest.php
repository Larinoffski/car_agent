<?php

use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\FakeLlmClock;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmClock;
use App\Shared\Llm\LlmRateLimited;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmRequestRejected;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\LlmServerError;
use App\Shared\Llm\Message;
use App\Shared\Llm\ResilientLlmClient;
use App\Shared\Llm\Role;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\Usage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function chainRequest(): LlmRequest
{
    return new LlmRequest('default', 's', [new Message(Role::User, [new TextBlock('hi')])]);
}

it('is a resilient client around the tracing one, and the tests do not wait', function () {
    expect(app(LlmClient::class))->toBeInstanceOf(ResilientLlmClient::class)
        ->and(app(LlmClock::class))->toBeInstanceOf(FakeLlmClock::class);
});

it('traces every attempt with its number and the fallback flag', function () {
    config(['llm.retry.max_attempts' => 2, 'llm.fallback_model' => 'default-fallback']);
    app(FakeLlmClient::class)->push(
        new LlmRateLimited('slow down', 1.0),
        new LlmServerError('boom'),
        new LlmResponse([new TextBlock('ok')], StopReason::EndTurn, new Usage(1000, 100), 'default-fallback'),
    );

    app(LlmClient::class)->chat(chainRequest());

    $rows = DB::table('llm_calls')->orderBy('id')->get();
    expect($rows->pluck('attempt')->all())->toBe([1, 2, 3])
        ->and($rows->pluck('is_fallback')->all())->toBe([false, false, true])
        ->and($rows->pluck('model')->all())->toBe(['default', 'default', 'default-fallback'])
        ->and($rows->pluck('error_class')->all())->toBe(['LlmRateLimited', 'LlmServerError', null])
        // 1000 * 1 + 100 * 5 micro-units at the placeholder prices of the fallback model
        ->and($rows[2]->cost_micros)->toBe(1500)
        ->and(app(LlmClock::class)->sleeps)->toBe([1.0]);
});

it('traces a rejected request once and does not retry it', function () {
    app(FakeLlmClient::class)->push(new LlmRequestRejected('bad request'), new LlmResponse([new TextBlock('ok')], StopReason::EndTurn, new Usage(1, 1), 'default'));

    expect(fn () => app(LlmClient::class)->chat(chainRequest()))->toThrow(LlmRequestRejected::class)
        ->and(DB::table('llm_calls')->count())->toBe(1);
});
