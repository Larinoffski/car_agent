<?php

namespace App\Shared\Llm;

/**
 * Scripted client for tests and the default offline setup: returns the queued responses in order,
 * then a fixed text answer. Holds test state, so it is bound per request (scoped), never as a singleton.
 */
final class FakeLlmClient implements LlmClient
{
    public const DEFAULT_ANSWER = 'This is a fake answer.';

    /** @var list<LlmResponse> */
    private array $queue = [];

    /** @var list<LlmRequest> */
    private array $requests = [];

    public function push(LlmResponse ...$responses): self
    {
        array_push($this->queue, ...$responses);

        return $this;
    }

    public function chat(LlmRequest $request): LlmResponse
    {
        $this->requests[] = $request;

        return array_shift($this->queue) ?? new LlmResponse(
            content: [new TextBlock(self::DEFAULT_ANSWER)],
            stopReason: StopReason::EndTurn,
            usage: new Usage(0, 0),
            model: $request->model,
        );
    }

    /**
     * @return list<LlmRequest> Every request received, in order.
     */
    public function requests(): array
    {
        return $this->requests;
    }
}
