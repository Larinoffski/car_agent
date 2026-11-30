<?php

namespace App\Shared\Llm;

/**
 * Retries a model call that failed in a way that may not repeat, then switches once to a fallback model (ADR 0065).
 *
 *  - A retryable LlmException (rate limit, server error, transport error) is retried up to `maxAttempts` attempts in
 *    all, waiting between them: the provider's `retry-after` when it is a finite positive number (capped, not jittered), else
 *    base * 2^(n-1) capped and spread by jitter between half and the whole of it.
 *  - When those are used up, one more attempt goes to the fallback model; its failure ends the call.
 *  - A failure that is not retryable (LlmRequestRejected) or not an LlmException at all is thrown at once: the same
 *    request would fail the same way, and a bug is not a provider's outage. No fallback either.
 *  - The budget fits the run: a wait that would end at or after the run's deadline (LlmTraceContext::$deadline) is not
 *    started and the remaining retries are skipped; if the deadline has not passed yet, the single attempt on the
 *    fallback model follows at once (it needs no wait), and if it has passed the last failure is thrown. There is no
 *    retry storm after a run has timed out.
 *
 * Decorator order: this class is the outer one, TracingLlmClient the inner, so every attempt is traced. Before each
 * attempt it puts the attempt number and the fallback flag in the LlmTraceContext, which the tracer writes to the row.
 */
final readonly class ResilientLlmClient implements DecoratesLlmClient
{
    public function __construct(
        private LlmClient $inner,
        private LlmClock $clock,
        private LlmTraceContext $context,
        private LlmRetrySettings $settings,
    ) {}

    public function inner(): LlmClient
    {
        return $this->inner;
    }

    public function chat(LlmRequest $request): LlmResponse
    {
        try {
            return $this->attempts($request);
        } finally {
            $this->context->attempt = 1;
            $this->context->fallback = false;
        }
    }

    private function attempts(LlmRequest $request): LlmResponse
    {
        $failure = null;
        for ($attempt = 1; $attempt <= $this->settings->maxAttempts; $attempt++) {
            $this->context->attempt = $attempt;
            $this->context->fallback = false;

            try {
                return $this->inner->chat($request);
            } catch (LlmException $e) {
                if (! $e->isRetryable()) {
                    throw $e;
                }
                $failure = $e;
            }

            if ($attempt < $this->settings->maxAttempts) {
                $delay = $this->delay($attempt, $failure);
                if (! $this->fits($delay)) {
                    // No time for this wait and the attempts after it: the one attempt on the fallback model, at once, if the
                    // deadline has not passed (checked below); past it there is nothing to try.
                    break;
                }
                $this->clock->sleep($delay);
            }
        }

        $fallback = $this->settings->fallbackModel;
        if ($failure === null || $fallback === null || $fallback === '' || $fallback === $request->model || ! $this->fits(0.0)) {
            throw $failure ?? new LlmServerError('No attempt was made.');
        }

        $this->context->attempt = min($attempt, $this->settings->maxAttempts) + 1;
        $this->context->fallback = true;

        return $this->inner->chat(new LlmRequest($fallback, $request->system, $request->messages, $request->tools, $request->maxTokens));
    }

    private function delay(int $attempt, LlmException $failure): float
    {
        $cap = $this->settings->maxDelaySeconds;
        // A provider's value is not trusted: a finite positive one is honoured up to the cap, anything else (NAN, INF, zero, negative) is replaced by the computed backoff.
        $asked = $failure instanceof LlmRateLimited ? $failure->retryAfterSeconds : null;
        if ($asked !== null && is_finite($asked) && $asked > 0) {
            return min($cap, $asked);
        }

        $backoff = min($cap, $this->settings->baseDelaySeconds * 2.0 ** ($attempt - 1));

        return $backoff * (0.5 + 0.5 * $this->clock->jitter());
    }

    /** Whether something that takes `$seconds` still ends before the deadline of the run. */
    private function fits(float $seconds): bool
    {
        $deadline = $this->context->deadline;

        return $deadline === null || $this->clock->now() + $seconds < $deadline;
    }
}
