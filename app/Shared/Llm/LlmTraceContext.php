<?php

namespace App\Shared\Llm;

/**
 * What the trace of a model call needs to know about the request or run it belongs to. Per-request state: bound
 * `scoped`, so Laravel (and Octane, after every request) drops it and a worker never carries one request's
 * correlation into the next (ADR 0033, ADR 0064). Nothing here is static.
 *
 * The middleware sets the request id, ConversationService the conversation and the turn, AnswerJudge the purpose,
 * AgentLoop the deadline of the run, ResilientLlmClient the attempt and the fallback flag before every attempt.
 */
final class LlmTraceContext
{
    public const string PURPOSE_AGENT = 'agent';

    public const string PURPOSE_JUDGE = 'judge';

    public ?string $requestId = null;

    public ?int $conversationId = null;

    /** The position the turn takes in its conversation. */
    public ?int $turnPosition = null;

    public string $purpose = self::PURPOSE_AGENT;

    /** The number of the attempt about to run, from 1, across the primary model and the fallback. */
    public int $attempt = 1;

    public bool $fallback = false;

    /** The end of the run's wall-clock budget, in seconds of LlmClock::now(); null when no run is bounding the calls. */
    public ?float $deadline = null;

    /** @var array<string, true> Models already warned about as having no price, in this request. */
    public array $unpricedWarned = [];
}
