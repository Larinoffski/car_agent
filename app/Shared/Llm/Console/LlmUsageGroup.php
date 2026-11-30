<?php

namespace App\Shared\Llm\Console;

/** What llm:usage adds up for one model and purpose, or for all of them. */
final class LlmUsageGroup
{
    public int $calls = 0;

    public int $errors = 0;

    public int $inputTokens = 0;

    public int $outputTokens = 0;

    public int $costMicros = 0;

    public int $unpriced = 0;

    public int $fallbacks = 0;

    /** @var list<int> */
    public array $latencies = [];

    public function __construct(public readonly string $model, public readonly string $purpose) {}

    public function add(?string $errorClass, int $input, int $output, ?int $costMicros, bool $fallback, int $latencyMs): void
    {
        $this->calls++;
        $this->errors += $errorClass === null ? 0 : 1;
        $this->inputTokens += $input;
        $this->outputTokens += $output;
        $this->costMicros += $costMicros ?? 0;
        $this->unpriced += $costMicros === null ? 1 : 0;
        $this->fallbacks += $fallback ? 1 : 0;
        $this->latencies[] = $latencyMs;
    }
}
