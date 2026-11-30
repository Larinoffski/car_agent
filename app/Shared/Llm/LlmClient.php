<?php

namespace App\Shared\Llm;

/**
 * The swap point of ADR 0022. The binding is a decorator chain (ADR 0064, ADR 0065): ResilientLlmClient around
 * TracingLlmClient around the implementation, so every attempt is traced. An implementation throws LlmException
 * subclasses for provider failures and returns a response otherwise.
 */
interface LlmClient
{
    /** @throws LlmException When the provider fails. */
    public function chat(LlmRequest $request): LlmResponse;
}
