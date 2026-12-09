<?php

namespace App\Shared\Llm;

final readonly class ToolDefinition
{
    /**
     * @param  array<string, mixed>  $inputSchema  JSON Schema of the tool input.
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema,
    ) {}
}
