<?php

namespace App\Shared\Llm;

/** The provider failed on its side (HTTP 5xx and its equivalents, overloaded included). Retryable. */
final class LlmServerError extends LlmException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
