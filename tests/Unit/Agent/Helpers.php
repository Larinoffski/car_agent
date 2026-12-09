<?php

use App\Modules\Agent\Tools\Tool;
use App\Modules\Agent\Tools\ToolResult;
use Psr\Log\AbstractLogger;

// Helpers of the unit tests of the agent. Each test file requires it, so a file can be run alone.

/** A tool whose behaviour is a closure, and which records the inputs it received. */
final class StubTool implements Tool
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @param  Closure(array<string, mixed>): ToolResult  $handler */
    public function __construct(
        private readonly string $name = 'stub',
        private readonly ?Closure $handler = null,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return "Stub tool {$this->name}.";
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['n' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10]],
            'required' => ['n'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $input): ToolResult
    {
        $this->calls[] = $input;

        return $this->handler === null ? ToolResult::ok('{"ok":true}') : ($this->handler)($input);
    }
}

/** A logger that keeps what it was given. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /** @return list<string> */
    public function levels(): array
    {
        return array_column($this->records, 'level');
    }
}
