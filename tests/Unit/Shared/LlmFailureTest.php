<?php

use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmException;
use App\Shared\Llm\LlmRateLimited;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmRequestRejected;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\LlmServerError;
use App\Shared\Llm\LlmTransportError;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\Usage;

it('tells retryable failures from the others', function (LlmException $e, bool $retryable) {
    expect($e->isRetryable())->toBe($retryable);
})->with([
    'rate limited' => [new LlmRateLimited('slow down', 2.5), true],
    'server error' => [new LlmServerError('boom'), true],
    'transport error' => [new LlmTransportError('timeout'), true],
    'request rejected' => [new LlmRequestRejected('bad request'), false],
]);

it('carries the retry-after of a rate limit, when the provider sent one', function () {
    expect((new LlmRateLimited('slow down', 2.5))->retryAfterSeconds)->toBe(2.5)
        ->and((new LlmRateLimited('slow down'))->retryAfterSeconds)->toBeNull();
});

it('throws a scripted failure in its place in the queue', function () {
    $client = (new FakeLlmClient)->push(new LlmServerError('boom'), new LlmResponse([new TextBlock('after')], StopReason::EndTurn, new Usage(1, 1), 'm'));

    expect(fn () => $client->chat(new LlmRequest('m', 's', [new Message(Role::User, [new TextBlock('hi')])])))->toThrow(LlmServerError::class, 'boom')
        ->and($client->chat(new LlmRequest('m', 's', [new Message(Role::User, [new TextBlock('hi')])]))->content[0]->text)->toBe('after')
        ->and($client->requests())->toHaveCount(2);
});
