<?php

namespace App\Shared\Llm;

final readonly class LlmRequest
{
    /**
     * @param  list<Message>  $messages
     * @param  list<ToolDefinition>  $tools
     */
    public function __construct(
        public string $model,
        public string $system,
        public array $messages,
        public array $tools = [],
        public int $maxTokens = 1024,
    ) {}
}
