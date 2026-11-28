<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Agent\Answer\FinalAnswerSchema;
use App\Shared\Llm\ToolDefinition;
use InvalidArgumentException;

/**
 * The tools that exist, by name. What a run may use is decided per run by an allow-list of names: the registry turns
 * an allow-list into the definitions the model is shown, and the executor refuses everything outside it.
 */
final readonly class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools;

    /**
     * @param  list<Tool>  $tools
     *
     * @throws InvalidArgumentException When two tools share a name, or one is named like the terminal tool `final_answer`, which the loop answers itself and never passes to a tool.
     */
    public function __construct(array $tools)
    {
        $byName = [];
        foreach ($tools as $tool) {
            if ($tool->name() === FinalAnswerSchema::TOOL_NAME) {
                throw new InvalidArgumentException('The tool name ['.FinalAnswerSchema::TOOL_NAME.'] is reserved for the final answer.');
            }
            if (isset($byName[$tool->name()])) {
                throw new InvalidArgumentException("Two tools are named [{$tool->name()}].");
            }
            $byName[$tool->name()] = $tool;
        }

        $this->tools = $byName;
    }

    public function find(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @param  list<string>  $allowed
     * @return list<ToolDefinition> In the order of the allow-list.
     *
     * @throws InvalidArgumentException When the allow-list names a tool that does not exist: a bug of the caller, not something to skip silently.
     */
    public function definitions(array $allowed): array
    {
        return array_map(function (string $name): ToolDefinition {
            $tool = $this->find($name) ?? throw new InvalidArgumentException("The allow-list names an unknown tool [{$name}].");

            return new ToolDefinition($tool->name(), $tool->description(), $tool->inputSchema());
        }, $allowed);
    }
}
