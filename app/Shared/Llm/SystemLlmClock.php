<?php

namespace App\Shared\Llm;

/** The real clock: a monotonic time, a real sleep, a random jitter. Stateless, so a singleton. */
final class SystemLlmClock implements LlmClock
{
    public function now(): float
    {
        return (float) hrtime(true) / 1e9;
    }

    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1_000_000.0));
        }
    }

    public function jitter(): float
    {
        return (float) mt_rand() / ((float) mt_getrandmax() + 1.0);
    }
}
