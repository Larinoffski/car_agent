<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Agent\Answer\PriorGrounding;
use App\Shared\Llm\ToolUseBlock;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs one tool call of the model, with the three checks that stand between the model and a tool: the name must be
 * on the allow-list of the run, the input must be valid against the tool's schema, and a failure of the tool becomes
 * an error result. Nothing here throws to the loop; the model gets a result it can react to.
 *
 * A message that goes to the model names what is wrong with its call and nothing else: an exception message can
 * hold SQL, paths or credentials, so it is logged and not sent.
 */
final readonly class ToolExecutor
{
    public function __construct(
        private ToolRegistry $registry,
        private InputValidator $validator,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param  list<string>  $allowed  The tool names this run may use.
     * @param  PriorGrounding  $evidence  What the conversation has shown to the model so far; given to a tool that implements SeesEvidence.
     */
    public function execute(ToolUseBlock $use, array $allowed, PriorGrounding $evidence = new PriorGrounding): ToolCall
    {
        $started = hrtime(true);
        $result = $this->run($use, $allowed, $evidence);

        return new ToolCall($use->id, $use->name, $use->input, $result, intdiv((int) (hrtime(true) - $started), 1_000_000));
    }

    /**
     * @param  list<string>  $allowed
     */
    private function run(ToolUseBlock $use, array $allowed, PriorGrounding $evidence): ToolResult
    {
        $tool = in_array($use->name, $allowed, true) ? $this->registry->find($use->name) : null;
        if ($tool === null) {
            // The same words for "not allowed" and "does not exist": the model learns nothing about tools it was not given.
            $this->logger->warning('The model called a tool that is not available in this run.', ['tool' => $use->name, 'allowed' => $allowed]);

            return ToolResult::error("The tool [{$use->name}] is not available. Use only the tools you were given.");
        }

        $errors = $this->validator->errors($tool->inputSchema(), $use->input);
        if ($errors !== []) {
            $this->logger->info('The model sent invalid tool input.', ['tool' => $use->name, 'errors' => $errors]);

            return ToolResult::error("Invalid input for the tool [{$use->name}]: ".implode('; ', $errors));
        }

        try {
            return ($tool instanceof SeesEvidence ? $tool->withEvidence($evidence) : $tool)->execute($use->input);
        } catch (Throwable $e) {
            $this->logger->error('A tool threw.', ['tool' => $use->name, 'exception' => $e]);

            return ToolResult::error("The tool [{$use->name}] failed. Try a different call or answer without it.");
        }
    }
}
