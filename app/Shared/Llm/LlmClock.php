<?php

namespace App\Shared\Llm;

/**
 * Time and chance for the retries of ResilientLlmClient, behind a contract so that a test does not wait and does not
 * depend on a random number. SystemLlmClock is the real one, FakeLlmClock the one of the tests.
 */
interface LlmClock
{
    /** A monotonic time in seconds; only differences mean anything. */
    public function now(): float;

    public function sleep(float $seconds): void;

    /** A number in [0, 1) that spreads the retries of many callers apart. */
    public function jitter(): float;
}
