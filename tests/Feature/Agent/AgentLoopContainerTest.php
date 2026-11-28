<?php

use App\Modules\Agent\Loop\AgentLoop;
use App\Modules\Agent\Loop\StopCause;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\Usage;

require_once __DIR__.'/Helpers.php';

/** @param  list<TextBlock|ToolUseBlock>  $blocks */
function containerTurn(array $blocks): LlmResponse
{
    return new LlmResponse($blocks, StopReason::ToolUse, new Usage(10, 5), 'fake-model');
}

it('runs from the container with the scoped fake client and the real tools', function () {
    $listing = agentListing(['title' => '2019 Toyota Camry', 'make' => 'Toyota', 'model' => 'Camry']);
    $fake = app(FakeLlmClient::class)->push(
        containerTurn([new ToolUseBlock('t1', 'search_listings', ['query' => 'toyota camry', 'make' => 'Toyota'])]),
        containerTurn([new ToolUseBlock('t2', 'final_answer', ['answer' => 'The Camry.', 'listing_ids' => [$listing->id]])]),
    );

    $result = app(AgentLoop::class)->run('Find me a Camry', [], ['search_listings', 'get_listing']);

    expect($result->stopCause)->toBe(StopCause::Completed)
        ->and($result->answer->listingIds)->toBe([$listing->id])
        ->and($result->toolCalls[0]->result->listingIds)->toBe([$listing->id])
        ->and(count($fake->requests()))->toBe(2);
});

it('reads the limits from config on every resolution', function () {
    config(['agent.limits.max_steps' => 1]);
    app(FakeLlmClient::class)->push(
        containerTurn([new ToolUseBlock('t1', 'search_listings', ['query' => 'camry'])]),
        containerTurn([new ToolUseBlock('t2', 'final_answer', ['answer' => 'x'])]),
    );

    $result = app(AgentLoop::class)->run('Find me a Camry', [], ['search_listings']);

    expect($result->stopCause)->toBe(StopCause::StepLimit)->and($result->steps)->toBe(1);
});

it('uses the model name and output limit of the config', function () {
    config(['agent.model' => 'some-model', 'agent.max_output_tokens' => 321]);
    $fake = app(FakeLlmClient::class);

    app(AgentLoop::class)->run('hello', [], []);

    expect($fake->requests()[0]->model)->toBe('some-model')->and($fake->requests()[0]->maxTokens)->toBe(321);
});
