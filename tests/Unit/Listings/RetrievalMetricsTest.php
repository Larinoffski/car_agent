<?php

use App\Modules\Listings\Retrieval\RetrievalMetrics;

// Worked by hand. Ranking [5, 3, 9, 1, 7], relevant {3, 7, 8}: the relevant listings are at ranks 2 and 5,
// and 8 is never returned.

it('computes recall@k as hits over min(k, number of relevant)', function () {
    $ranked = [5, 3, 9, 1, 7];

    // k = 5: 2 hits, min(5, 3) = 3. k = 2: 1 hit, min(2, 3) = 2. k = 1: no hit.
    expect(RetrievalMetrics::recallAtK($ranked, [3, 7, 8], 5))->toEqualWithDelta(2 / 3, 1e-12)
        ->and(RetrievalMetrics::recallAtK($ranked, [3, 7, 8], 2))->toEqualWithDelta(0.5, 1e-12)
        ->and(RetrievalMetrics::recallAtK($ranked, [3, 7, 8], 1))->toBe(0.0);
});

it('caps the recall denominator at k, so a query with many relevant listings can reach 1', function () {
    // 20 relevant listings, k = 3, all three returned are relevant.
    expect(RetrievalMetrics::recallAtK([1, 2, 3], range(1, 20), 3))->toBe(1.0);
});

it('computes the reciprocal rank of the first relevant listing within k', function () {
    $ranked = [5, 3, 9, 1, 7];

    expect(RetrievalMetrics::reciprocalRankAtK($ranked, [3, 7], 5))->toBe(0.5)
        ->and(RetrievalMetrics::reciprocalRankAtK($ranked, [7], 5))->toBe(0.2)
        ->and(RetrievalMetrics::reciprocalRankAtK($ranked, [7], 4))->toBe(0.0)
        ->and(RetrievalMetrics::reciprocalRankAtK($ranked, [5], 5))->toBe(1.0)
        ->and(RetrievalMetrics::reciprocalRankAtK($ranked, [42], 5))->toBe(0.0);
});

it('computes nDCG@k with binary relevance', function () {
    $ranked = [5, 3, 9, 1, 7];

    // k = 5: DCG = 1/log2(3) + 1/log2(6) = 0.63093 + 0.38685 = 1.01778.
    //        IDCG (3 relevant fill ranks 1 to 3) = 1 + 1/log2(3) + 1/log2(4) = 1 + 0.63093 + 0.5 = 2.13093.
    // k = 2: DCG = 1/log2(3) = 0.63093; IDCG (2 slots) = 1 + 0.63093 = 1.63093.
    expect(RetrievalMetrics::ndcgAtK($ranked, [3, 7, 8], 5))->toEqualWithDelta(1.01778 / 2.13093, 1e-4)
        ->and(RetrievalMetrics::ndcgAtK($ranked, [3, 7, 8], 2))->toEqualWithDelta(0.63093 / 1.63093, 1e-4);
});

it('gives nDCG 1 for a perfect ranking and 0 for none', function () {
    expect(RetrievalMetrics::ndcgAtK([3, 7, 8, 1], [3, 7, 8], 4))->toEqualWithDelta(1.0, 1e-12)
        ->and(RetrievalMetrics::ndcgAtK([1, 2, 4], [3, 7, 8], 3))->toBe(0.0);
});

it('gives 0 for an empty ranking', function () {
    expect(RetrievalMetrics::recallAtK([], [1], 10))->toBe(0.0)
        ->and(RetrievalMetrics::reciprocalRankAtK([], [1], 10))->toBe(0.0)
        ->and(RetrievalMetrics::ndcgAtK([], [1], 10))->toBe(0.0);
});

it('ignores results beyond k', function () {
    expect(RetrievalMetrics::recallAtK([1, 2, 3], [3], 2))->toBe(0.0)
        ->and(RetrievalMetrics::ndcgAtK([1, 2, 3], [3], 2))->toBe(0.0);
});

it('refuses an empty relevant set and a k below 1', function () {
    expect(fn () => RetrievalMetrics::recallAtK([1], [], 10))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RetrievalMetrics::ndcgAtK([1], [], 10))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RetrievalMetrics::reciprocalRankAtK([1], [1], 0))->toThrow(InvalidArgumentException::class);
});
