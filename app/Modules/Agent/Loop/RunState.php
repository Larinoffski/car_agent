<?php

namespace App\Modules\Agent\Loop;

use App\Modules\Agent\Tools\ToolCall;
use App\Shared\Llm\Message;
use App\Shared\Llm\Usage;
use App\Shared\Translation\Language;

/**
 * What one run accumulates. Created by AgentLoop::run and dropped with it: the loop itself keeps nothing.
 */
final class RunState
{
    /** @var list<Message> What the next request carries: the history, then the run. */
    public array $messages;

    /** @var list<Message> The run only. */
    public array $transcript = [];

    /** @var list<ToolCall> */
    public array $toolCalls = [];

    public int $inputTokens = 0;

    public int $outputTokens = 0;

    public int $steps = 0;

    private readonly int $startedAt;

    /**
     * @param  list<Message>  $history
     * @param  Language  $language  The language of the user's message, for the fallback answer.
     */
    public function __construct(array $history, public readonly Language $language = Language::En)
    {
        $this->messages = $history;
        $this->startedAt = hrtime(true);
    }

    public function add(Message $message): void
    {
        $this->messages[] = $message;
        $this->transcript[] = $message;
    }

    public function addUsage(Usage $usage): void
    {
        $this->inputTokens += $usage->inputTokens;
        $this->outputTokens += $usage->outputTokens;
    }

    public function usage(): Usage
    {
        return new Usage($this->inputTokens, $this->outputTokens);
    }

    public function elapsedSeconds(): float
    {
        return (float) (hrtime(true) - $this->startedAt) / 1e9;
    }

    public function elapsedMs(): int
    {
        return (int) ($this->elapsedSeconds() * 1000.0);
    }
}
