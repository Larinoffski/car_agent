<?php

namespace App\Shared\Llm;

/** The provider rejected the request itself (HTTP 4xx other than 429: bad request, authentication, permission). Not retryable: the same request fails the same way. */
final class LlmRequestRejected extends LlmException
{
    public function isRetryable(): bool
    {
        return false;
    }
}
