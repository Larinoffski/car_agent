<?php

namespace App\Modules\Agent\Tools;

/**
 * One tool call of a run: what the model asked for, what came back and how long it took.
 */
final readonly class ToolCall
{
    /**
     * @param  array<string, mixed>  $input  As the model sent it, valid or not.
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $input,
        public ToolResult $result,
        public int $durationMs,
    ) {}
}
