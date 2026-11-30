<?php

namespace App\Shared\Llm;

/**
 * A clock for tests: time moves only when `sleep` or `advance` says so, and `sleep` records what it was asked for
 * instead of waiting. Holds state, so it is bound per request in tests (scoped), like FakeLlmClient.
 */
final class FakeLlmClock implements LlmClock
{
    /** @var list<float> The durations of the sleeps, in order. */
    public array $sleeps = [];

    /** What jitter() returns; 1.0 keeps the whole delay, 0.0 halves it. */
    public float $jitter = 1.0;

    private float $now = 0.0;

    public function now(): float
    {
        return $this->now;
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->now += $seconds;
    }

    /** Moves time without recording a sleep: a call that takes a while. */
    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }

    public function jitter(): float
    {
        return $this->jitter;
    }
}
