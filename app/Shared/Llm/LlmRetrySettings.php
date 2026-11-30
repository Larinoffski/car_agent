<?php

namespace App\Shared\Llm;

/** The retry budget of one model call, from config/llm.php `retry` and `fallback_model`. */
final readonly class LlmRetrySettings
{
    /**
     * @param  int  $maxAttempts  Attempts on the requested model, the first included.
     * @param  string|null  $fallbackModel  The model of the one attempt after those; null or empty for none.
     */
    public function __construct(
        public int $maxAttempts,
        public float $baseDelaySeconds,
        public float $maxDelaySeconds,
        public ?string $fallbackModel,
    ) {}

    public static function fromConfig(): self
    {
        $fallback = config('llm.fallback_model');

        return new self(
            config()->integer('llm.retry.max_attempts'),
            config()->integer('llm.retry.base_delay_ms') / 1000,
            config()->integer('llm.retry.max_delay_ms') / 1000,
            is_string($fallback) && $fallback !== '' ? $fallback : null,
        );
    }
}
