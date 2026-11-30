<?php

return [

    /*
    | LLM client implementation (ADR 0022): fake (scripted), rule_based (a mock for demonstrations, ADR 0059),
    | anthropic (stub), openai (stub). Whichever it is, every attempt is traced in `llm_calls` (ADR 0064).
    */
    'provider' => env('LLM_PROVIDER', 'fake'),

    /*
    | Prices in integer micro-units of the currency per million tokens (1 000 000 micro-units = 1 unit), by the model
    | name the response reports. THE NUMBERS BELOW ARE PLACEHOLDERS: no real price list was consulted; replace them
    | when a real provider is chosen (ADR 0066). A model that is not listed costs "unknown" (null in `llm_calls`), never
    | a guess; the fake client reports no tokens, so its cost is 0, and the stand-in is free.
    */
    'currency' => 'XXX',
    'prices' => [
        'default' => ['input' => 3_000_000, 'output' => 15_000_000],
        'default-fallback' => ['input' => 1_000_000, 'output' => 5_000_000],
        'recorded' => ['input' => 3_000_000, 'output' => 15_000_000],
        'fake-model' => ['input' => 3_000_000, 'output' => 15_000_000],
        'rule-based' => ['input' => 0, 'output' => 0],
    ],

    /*
    | Retries of a model call that failed in a way that may pass (rate limit, server error, transport error; ADR 0065):
    | 'max_attempts' attempts on the requested model in all (the first included), waiting base * 2^(n-1) milliseconds
    | between them (jittered, at most 'max_delay_ms'; a provider's retry-after replaces it, capped the same). Then one
    | attempt on 'fallback_model' (empty for none). The run's wall-clock limit (agent.limits.timeout_seconds) bounds
    | all of it: no wait starts that would end after the run's deadline.
    */
    'retry' => [
        'max_attempts' => (int) env('LLM_RETRY_MAX_ATTEMPTS', 3),
        'base_delay_ms' => (int) env('LLM_RETRY_BASE_DELAY_MS', 500),
        'max_delay_ms' => (int) env('LLM_RETRY_MAX_DELAY_MS', 8000),
    ],
    'fallback_model' => env('LLM_FALLBACK_MODEL', 'default-fallback'),

    /*
    | Cost ceiling of one conversation (ADR 0066), over the cost of all traced calls of the conversation. A turn that
    | starts at or above it is refused with 403; a run that reaches it ends with the stop cause `cost_limit`. Calls of a
    | model without a price have no cost, so they count by tokens against 'conversation_unpriced_tokens'. THE VALUES ARE
    | PLACEHOLDERS, like the prices: 5 000 000 micro-units is 5 units of the currency.
    */
    'limits' => [
        'conversation_cost_micros' => (int) env('LLM_CONVERSATION_COST_MICROS', 5_000_000),
        'conversation_unpriced_tokens' => (int) env('LLM_CONVERSATION_UNPRICED_TOKENS', 500_000),
    ],

    /*
    | How long `llm_calls` rows are kept (php artisan conversations:purge deletes the older ones too). Not shorter than
    | agent.retention.conversation_days: the cost ceiling of a conversation reads these rows (ADR 0064), so a shorter
    | value is raised to the conversation retention where the purge reads it.
    */
    'retention' => [
        'trace_days' => (int) env('LLM_TRACE_RETENTION_DAYS', 90),
    ],

];
