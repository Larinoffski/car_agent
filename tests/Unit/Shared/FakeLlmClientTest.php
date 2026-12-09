<?php

use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolResultBlock;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\Usage;

function llmResponse(string $text, StopReason $stop = StopReason::EndTurn): LlmResponse
{
    return new LlmResponse([new TextBlock($text)], $stop, new Usage(10, 5), 'fake-model');
}

function llmRequest(string $text = 'hi'): LlmRequest
{
    return new LlmRequest('fake-model', 'You are a test.', [new Message(Role::User, [new TextBlock($text)])]);
}

it('returns the scripted responses in order', function () {
    $client = (new FakeLlmClient)->push(
        new LlmResponse([new ToolUseBlock('t1', 'search', ['q' => 'bmw'])], StopReason::ToolUse, new Usage(1, 2), 'fake-model'),
        llmResponse('done'),
    );

    $first = $client->chat(llmRequest());
    $second = $client->chat(llmRequest());

    expect($first->stopReason)->toBe(StopReason::ToolUse)
        ->and($first->content[0])->toBeInstanceOf(ToolUseBlock::class)
        ->and($first->content[0]->input)->toBe(['q' => 'bmw'])
        ->and($second->content[0]->text)->toBe('done');
});

it('records every request it receives', function () {
    $client = new FakeLlmClient;
    $one = llmRequest('one');
    $two = new LlmRequest('fake-model', '', [new Message(Role::User, [new ToolResultBlock('t1', 'found', isError: true)])]);

    $client->chat($one);
    $client->chat($two);

    expect($client->requests())->toBe([$one, $two]);
});

it('answers with a fixed text when the queue is empty', function () {
    $response = (new FakeLlmClient)->chat(llmRequest());

    expect($response->content)->toHaveCount(1)
        ->and($response->content[0]->text)->toBe(FakeLlmClient::DEFAULT_ANSWER)
        ->and($response->stopReason)->toBe(StopReason::EndTurn)
        ->and($response->model)->toBe('fake-model');
});

it('falls back to the default answer after the queue runs out', function () {
    $client = (new FakeLlmClient)->push(llmResponse('scripted'));

    $client->chat(llmRequest());

    expect($client->chat(llmRequest())->content[0]->text)->toBe(FakeLlmClient::DEFAULT_ANSWER);
});
