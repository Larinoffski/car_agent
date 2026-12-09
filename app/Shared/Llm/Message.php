<?php

namespace App\Shared\Llm;

final readonly class Message
{
    /**
     * @param  list<TextBlock|ToolUseBlock|ToolResultBlock>  $content
     */
    public function __construct(
        public Role $role,
        public array $content,
    ) {}
}
