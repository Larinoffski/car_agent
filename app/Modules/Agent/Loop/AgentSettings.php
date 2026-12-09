<?php

namespace App\Modules\Agent\Loop;

/**
 * The model name, the output limit of one call and the hard limits of one run, from config/agent.php.
 */
final readonly class AgentSettings
{
    public function __construct(
        public string $model,
        public int $maxOutputTokens,
        public int $maxSteps,
        public int $tokenBudget,
        public float $timeoutSeconds,
        public int $maxToolCallsPerStep,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            config()->string('agent.model'),
            config()->integer('agent.max_output_tokens'),
            config()->integer('agent.limits.max_steps'),
            config()->integer('agent.limits.token_budget'),
            config()->float('agent.limits.timeout_seconds'),
            config()->integer('agent.limits.max_tool_calls_per_step'),
        );
    }
}
