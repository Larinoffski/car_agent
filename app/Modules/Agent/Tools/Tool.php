<?php

namespace App\Modules\Agent\Tools;

/**
 * A capability the model can call. Several implementations, so an interface (ADR 0053). The input reaches `execute`
 * only after it was validated against `inputSchema()`; a tool does not re-validate its shape.
 */
interface Tool
{
    /** The name the model calls the tool by: lowercase letters, digits and underscores. */
    public function name(): string;

    public function description(): string;

    /**
     * @return array<string, mixed> JSON Schema of the input; an object schema with `additionalProperties: false`.
     */
    public function inputSchema(): array;

    /**
     * @param  array<string, mixed>  $input  Valid against the schema.
     */
    public function execute(array $input): ToolResult;
}
