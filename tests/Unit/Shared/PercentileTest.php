<?php

use App\Shared\Llm\Percentile;

// The nearest-rank percentile: the smallest value such that at least p percent of the values are at or below it.

it('takes the nearest rank', function (array $values, int $p, ?int $expected) {
    expect(Percentile::nearestRank($values, $p))->toBe($expected);
})->with([
    'median of five' => [[10, 20, 30, 40, 50], 50, 30],
    'p95 of five' => [[10, 20, 30, 40, 50], 95, 50],
    'median of four' => [[10, 20, 30, 40], 50, 20],
    'p95 of twenty' => [range(1, 20), 95, 19],
    'p100' => [[5, 1, 3], 100, 5],
    'one value' => [[7], 95, 7],
    'unsorted input' => [[50, 10, 40, 20, 30], 50, 30],
    'no values' => [[], 50, null],
]);
