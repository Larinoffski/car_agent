<?php

use App\Shared\Llm\SystemLlmClock;

// The only test that touches the real clock: the other tests use FakeLlmClock and never wait.

it('has a monotonic now', function () {
    $clock = new SystemLlmClock;
    $previous = $clock->now();

    foreach (range(1, 1000) as $ignored) {
        $now = $clock->now();
        expect($now)->toBeGreaterThanOrEqual($previous);
        $previous = $now;
    }
});

it('moves now forward by about what it slept', function () {
    $clock = new SystemLlmClock;
    $before = $clock->now();

    $clock->sleep(0.02);

    expect($clock->now() - $before)->toBeGreaterThanOrEqual(0.015)->toBeLessThan(1.0);
});

it('has a jitter in [0, 1)', function () {
    $clock = new SystemLlmClock;

    foreach (range(1, 1000) as $ignored) {
        expect($clock->jitter())->toBeGreaterThanOrEqual(0.0)->toBeLessThan(1.0);
    }
});

it('returns at once from a sleep of zero or less', function () {
    $clock = new SystemLlmClock;
    $before = $clock->now();

    $clock->sleep(0);
    $clock->sleep(-5.0);

    expect($clock->now() - $before)->toBeLessThan(0.05);
});
