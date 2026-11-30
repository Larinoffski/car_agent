<?php

namespace App\Shared\Llm;

use RuntimeException;

/**
 * A failure of a model call, in provider-neutral terms. A real adapter (AnthropicLlmClient, OpenAiLlmClient) must map
 * what its SDK or HTTP layer reports onto one of the four subclasses and throw that; anything else it throws is not
 * retried and does not trigger the fallback model (ADR 0065).
 *
 * The message must not hold request or response text or personal data: it is stored, sanitised, in `llm_calls` and
 * written to the logs.
 */
abstract class LlmException extends RuntimeException
{
    /** Whether the same call may succeed when it is sent again, to this model or to the fallback model. */
    abstract public function isRetryable(): bool;
}
