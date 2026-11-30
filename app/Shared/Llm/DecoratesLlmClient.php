<?php

namespace App\Shared\Llm;

/** A model client that wraps another one (tracing, retries); `app:ready` follows it to the implementation that does the work. */
interface DecoratesLlmClient extends LlmClient
{
    public function inner(): LlmClient;
}
