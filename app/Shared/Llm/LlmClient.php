<?php

namespace App\Shared\Llm;

interface LlmClient
{
    public function chat(LlmRequest $request): LlmResponse;
}
