<?php

use App\Shared\Llm\LlmPricing;
use App\Shared\Llm\Usage;

// Prices are integer micro-units of currency per million tokens; the cost of a call is an integer number of micro-units.

function pricing(): LlmPricing
{
    return new LlmPricing([
        'm' => ['input' => 3_000_000, 'output' => 15_000_000],
        'cheap' => ['input' => 400_000, 'output' => 500_000],
        'free' => ['input' => 0, 'output' => 0],
    ]);
}

it('computes the cost in integer micro-units', function () {
    // 1200 * 3 + 300 * 15 = 8100 micro-units
    expect(pricing()->cost('m', new Usage(1200, 300)))->toBe(8100)
        ->and(pricing()->cost('free', new Usage(1000, 1000)))->toBe(0);
});

it('rounds the total half up, once', function () {
    // 1 token at 0.4 micro-units rounds to 0; 1 token at 0.5 rounds to 1; 1 + 1 tokens: 0.4 + 0.5 = 0.9 rounds to 1
    expect(pricing()->cost('cheap', new Usage(1, 0)))->toBe(0)
        ->and(pricing()->cost('cheap', new Usage(0, 1)))->toBe(1)
        ->and(pricing()->cost('cheap', new Usage(1, 1)))->toBe(1)
        ->and(pricing()->cost('cheap', new Usage(0, 0)))->toBe(0);
});

it('does not overflow on a large call', function () {
    expect(pricing()->cost('m', new Usage(10_000_000, 10_000_000)))->toBe(180_000_000)
        ->and(pricing()->cost('m', new Usage(10_000_000, 10_000_000)))->toBeInt();
});

it('says the cost is unknown for a model that is not in the table, and never guesses', function () {
    expect(pricing()->cost('nobody', new Usage(1200, 300)))->toBeNull()
        ->and(pricing()->knows('m'))->toBeTrue()
        ->and(pricing()->knows('nobody'))->toBeFalse();
});

it('gives an unknown cost, not an exception, when tokens times price overflows an integer', function () {
    expect(pricing()->cost('m', new Usage(PHP_INT_MAX, 0)))->toBeNull()
        ->and(pricing()->cost('m', new Usage(0, PHP_INT_MAX)))->toBeNull()
        ->and(pricing()->cost('m', new Usage(PHP_INT_MAX / 2, PHP_INT_MAX / 2)))->toBeNull()
        ->and(pricing()->cost('free', new Usage(PHP_INT_MAX, PHP_INT_MAX)))->toBe(0);
});
