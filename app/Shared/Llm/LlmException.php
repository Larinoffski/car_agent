<?php

namespace App\Shared\Llm;

use RuntimeException;

/**
 * A failure of a model call, in provider-neutral terms. A real adapter (AnthropicLlmClient, OpenAiLlmClient) must map
 * what its SDK or HTTP layer reports onto one of the four subclasses and throw that; anything else it throws is not
 * retried and does not trigger the fallback model (ADR 0065).
 *
 * THE MESSAGE MUST NOT HOLD REQUEST OR RESPONSE TEXT, A URL WITH A QUERY, OR PERSONAL DATA: status, kind and a retry hint
 * only. It is the one message that is stored (sanitised and cut) in `llm_calls` and written to the logs; the message of
 * any other throwable is never stored, only its class name (LlmErrorText). An adapter builds the message itself and
 * does not forward the text of the SDK or HTTP exception.
 */
abstract class LlmException extends RuntimeException
{
    /** Whether the same call may succeed when it is sent again, to this model or to the fallback model. */
    abstract public function isRetryable(): bool;
}
