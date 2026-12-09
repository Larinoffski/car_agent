<?php

namespace App\Shared\Llm;

use App\Shared\StandIn;
use Throwable;

/**
 * Scripted client for tests and the default offline setup: returns the queued responses in order,
 * then a fixed text answer. A queued Throwable (an LlmException, to drive the retries) is thrown in its place. Holds test state, so it is bound per request (scoped), never as a singleton.
 */
final class FakeLlmClient implements LlmClient, StandIn
{
    public const DEFAULT_ANSWER = 'This is a fake answer.';

    /** @var list<LlmResponse|Throwable> */
    private array $queue = [];

    /** @var list<LlmRequest> */
    private array $requests = [];

    public function push(LlmResponse|Throwable ...$responses): self
    {
        array_push($this->queue, ...$responses);

        return $this;
    }

    public function chat(LlmRequest $request): LlmResponse
    {
        $this->requests[] = $request;

        $next = array_shift($this->queue);
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next ?? new LlmResponse(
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
