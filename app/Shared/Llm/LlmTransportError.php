<?php

namespace App\Shared\Llm;

/** The call did not get an answer: connection failure, DNS, TLS, a timeout. Retryable. */
final class LlmTransportError extends LlmException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
