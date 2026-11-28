<?php

use App\Modules\Knowledge\Retrieval\ChanceBaseline;

// Worked by hand: 10 chunks in the pool, 1 relevant, a random ranking, top 5.

it('expects recall k / pool for one relevant chunk', function () {
    expect(ChanceBaseline::expected(pool: 10, relevant: 1, documentChunks: 1, k: 5)['recall'])->toEqualWithDelta(0.5, 1e-12);
});

it('expects a reciprocal rank of (1 + 1/2 + 1/3 + 1/4 + 1/5) / pool for one relevant chunk', function () {
    expect(ChanceBaseline::expected(10, 1, 1, 5)['rr'])->toEqualWithDelta((1 + 1 / 2 + 1 / 3 + 1 / 4 + 1 / 5) / 10, 1e-12);
});

it('expects an nDCG of the discount sum over the pool for one relevant chunk', function () {
    $discounts = array_sum(array_map(fn (int $i): float => 1 / log($i + 1, 2), range(1, 5)));

    expect(ChanceBaseline::expected(10, 1, 1, 5)['ndcg'])->toEqualWithDelta($discounts / 10, 1e-12);
});

it('expects a document hit of 1 - C(pool - c, k) / C(pool, k) for a document of c chunks', function () {
    // c = 2: 1 - C(8, 5) / C(10, 5) = 1 - 56 / 252.
    expect(ChanceBaseline::expected(10, 1, 2, 5)['documentHit'])->toEqualWithDelta(1 - 56 / 252, 1e-12);
});

it('expects everything from a ranking that cannot miss: all chunks relevant', function () {
    $expected = ChanceBaseline::expected(pool: 8, relevant: 8, documentChunks: 8, k: 5);

    expect($expected['recall'])->toEqualWithDelta(1.0, 1e-12)
        ->and($expected['rr'])->toEqualWithDelta(1.0, 1e-12)
        ->and($expected['ndcg'])->toEqualWithDelta(1.0, 1e-12)
        ->and($expected['documentHit'])->toEqualWithDelta(1.0, 1e-12);
});

it('uses a pool smaller than k as the whole ranking', function () {
    $expected = ChanceBaseline::expected(pool: 3, relevant: 1, documentChunks: 1, k: 5);

    expect($expected['recall'])->toEqualWithDelta(1.0, 1e-12)
        ->and($expected['rr'])->toEqualWithDelta((1 + 1 / 2 + 1 / 3) / 3, 1e-12);
});

it('expects 0 on the chunk metrics when no chunk is relevant, and still a document hit', function () {
    $expected = ChanceBaseline::expected(pool: 10, relevant: 0, documentChunks: 2, k: 5);

    expect($expected['recall'])->toBe(0.0)->and($expected['rr'])->toBe(0.0)->and($expected['ndcg'])->toBe(0.0)
        ->and($expected['documentHit'])->toEqualWithDelta(1 - 56 / 252, 1e-12);
});

it('expects the same recall whatever the number of relevant chunks while they fit in the top k', function () {
    // E[hits] = k * relevant / pool, divided by min(k, relevant): k / pool for 1 and for 4 relevant chunks alike.
    expect(ChanceBaseline::expected(20, 4, 4, 5)['recall'])->toEqualWithDelta(0.25, 1e-12)
        ->and(ChanceBaseline::expected(20, 1, 1, 5)['recall'])->toEqualWithDelta(0.25, 1e-12);
});
