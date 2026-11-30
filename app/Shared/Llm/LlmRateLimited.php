<?php

namespace App\Shared\Llm;

/** The provider refused the call for now (HTTP 429 and its equivalents). Retryable. */
final class LlmRateLimited extends LlmException
{
    /** @param  float|null  $retryAfterSeconds  What the provider asked to wait, when it said. */
    public function __construct(string $message, public readonly ?float $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }

    public function isRetryable(): bool
    {
        return true;
    }
}
