<?php

namespace App\Shared\Llm\Console;

/** What llm:usage reports for one model and purpose, or for all of them, as the database aggregated it. */
final readonly class LlmUsageGroup
{
    public function __construct(
        public string $model,
        public string $purpose,
        public int $calls,
        public int $errors,
        public int $inputTokens,
        public int $outputTokens,
        public int $costMicros,
        public int $unpriced,
        public int $fallbacks,
        public int $p50,
        public int $p95,
    ) {}
}
