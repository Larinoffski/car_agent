<?php

namespace App\Shared\Llm;

use App\Shared\DriverNotImplemented;

/**
 * Stub: selected by LLM_PROVIDER=openai, fails loudly when used (ADR 0022).
 */
final class OpenAiLlmClient implements LlmClient
{
    public function chat(LlmRequest $request): LlmResponse
    {
        throw DriverNotImplemented::for('the LLM client', 'openai');
    }
}
