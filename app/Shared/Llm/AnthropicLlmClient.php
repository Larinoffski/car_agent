<?php

namespace App\Shared\Llm;

use App\Shared\DriverNotImplemented;

/**
 * Stub: selected by LLM_PROVIDER=anthropic, fails loudly when used (ADR 0022).
 *
 * A real adapter must throw the typed failures of this namespace (LlmRateLimited, LlmServerError, LlmTransportError,
 * LlmRequestRejected), so that the retries and the fallback model of ResilientLlmClient work (ADR 0065).
 *
 * Open point for the real adapter: the stored transcript can hold consecutive user-role messages (the tool result of
 * `final_answer`, then an `[action outcome]` notice, then the next user text). Providers that require alternating
 * roles reject that, so the adapter must merge consecutive messages of one role into one when it maps an LlmRequest.
 * Nothing merges them today, on purpose: the stored transcript stays exact (docs/agent.md, open points).
 */
final class AnthropicLlmClient implements LlmClient
{
    public function chat(LlmRequest $request): LlmResponse
    {
        throw DriverNotImplemented::for('the LLM client', 'anthropic');
    }
}
