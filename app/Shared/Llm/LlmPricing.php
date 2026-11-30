<?php

namespace App\Shared\Llm;

/**
 * The cost of a model call in integer micro-units of the currency (1 000 000 micro-units = 1 unit), from a table of
 * prices per million tokens in micro-units (config/llm.php `prices`; the prices in the repository are placeholders,
 * ADR 0066). No floats: tokens times price is an integer, rounded half up once, on the total of input and output.
 * A model that is not in the table has no cost, not a guessed one.
 */
final readonly class LlmPricing
{
    private const int PER = 1_000_000;

    /** @param  array<string, array{input: int, output: int}>  $prices  Model => price of a million input and output tokens, in micro-units. */
    public function __construct(private array $prices) {}

    public function knows(string $model): bool
    {
        return isset($this->prices[$model]);
    }

    /** @return int|null Micro-units; null when the model has no price. */
    public function cost(string $model, Usage $usage): ?int
    {
        $price = $this->prices[$model] ?? null;
        if ($price === null) {
            return null;
        }

        return intdiv($usage->inputTokens * $price['input'] + $usage->outputTokens * $price['output'] + intdiv(self::PER, 2), self::PER);
    }
}
