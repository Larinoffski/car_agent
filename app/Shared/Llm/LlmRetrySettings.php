<?php

namespace App\Shared\Llm;

use InvalidArgumentException;

/** The retry budget of one model call, from config/llm.php `retry` and `fallback_model`. */
final readonly class LlmRetrySettings
{
    /** The most attempts on one model that a configuration may ask for: more is a retry storm, not resilience. */
    public const int MAX_ATTEMPTS_LIMIT = 10;

    /**
     * @param  int  $maxAttempts  Attempts on the requested model, the first included; 1 to MAX_ATTEMPTS_LIMIT.
     * @param  float  $baseDelaySeconds  Finite, not negative.
     * @param  float  $maxDelaySeconds  Finite, not below the base.
     * @param  string|null  $fallbackModel  The model of the one attempt after those; null or empty for none.
     *
     * @throws InvalidArgumentException When a number is outside what is described above.
     */
    public function __construct(
        public int $maxAttempts,
        public float $baseDelaySeconds,
        public float $maxDelaySeconds,
        public ?string $fallbackModel,
    ) {
        if ($maxAttempts < 1 || $maxAttempts > self::MAX_ATTEMPTS_LIMIT) {
            throw new InvalidArgumentException('llm.retry.max_attempts must be between 1 and '.self::MAX_ATTEMPTS_LIMIT.", got {$maxAttempts}.");
        }
        if (! is_finite($baseDelaySeconds) || $baseDelaySeconds < 0) {
            throw new InvalidArgumentException('llm.retry.base_delay_ms must be a finite number, not negative.');
        }
        if (! is_finite($maxDelaySeconds) || $maxDelaySeconds < $baseDelaySeconds) {
            throw new InvalidArgumentException('llm.retry.max_delay_ms must be a finite number, not below llm.retry.base_delay_ms.');
        }
    }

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
