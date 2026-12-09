<?php

namespace App\Shared\Llm;

/**
 * The result of a tool call, sent back inside a user message.
 */
final readonly class ToolResultBlock
{
    public function __construct(
        public string $toolUseId,
        public string $content,
        public bool $isError = false,
    ) {}
}
