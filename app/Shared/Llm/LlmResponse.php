<?php

namespace App\Shared\Llm;

final readonly class LlmResponse
{
    /**
     * @param  list<TextBlock|ToolUseBlock>  $content
     */
    public function __construct(
        public array $content,
        public StopReason $stopReason,
        public Usage $usage,
        public string $model,
    ) {}
}
