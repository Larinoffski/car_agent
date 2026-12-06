<?php

namespace App\Modules\Listings\Retrieval;

use InvalidArgumentException;

/**
 * Retrieval metrics with binary relevance for one query: a listing is relevant or not. $ranked is the result in
 * rank order (ids), $relevant the ids of every relevant listing.
 *
 * recall@k divides by min(k, number of relevant), not by the number of relevant: a query with 300 relevant
 * listings cannot return them all in ten places, and a result of ten relevant listings should score 1.
 */
final class RetrievalMetrics
{
    /**
     * @param  list<int>  $ranked
     * @param  list<int>  $relevant
     */
    public static function recallAtK(array $ranked, array $relevant, int $k): float
    {
        $relevant = self::relevantSet($relevant, $k);

        return self::hits(self::top($ranked, $k), $relevant) / min($k, count($relevant));
    }

    /**
     * @param  list<int>  $ranked
     * @param  list<int>  $relevant
     */
    public static function reciprocalRankAtK(array $ranked, array $relevant, int $k): float
    {
        $relevant = self::relevantSet($relevant, $k);

        foreach (self::top($ranked, $k) as $i => $id) {
            if (isset($relevant[$id])) {
                return 1 / ($i + 1);
            }
        }

        return 0.0;
    }

    /**
     * @param  list<int>  $ranked
     * @param  list<int>  $relevant
     */
    public static function ndcgAtK(array $ranked, array $relevant, int $k): float
    {
        $relevant = self::relevantSet($relevant, $k);

        $dcg = 0.0;
        foreach (self::top($ranked, $k) as $i => $id) {
            if (isset($relevant[$id])) {
                $dcg += 1.0 / log($i + 2, 2);
            }
        }

        $ideal = 0.0;
        for ($i = 0; $i < min($k, count($relevant)); $i++) {
            $ideal += 1.0 / log($i + 2, 2);
        }

        return $dcg / $ideal;
    }

    /**
     * @param  list<int>  $relevant
     * @return array<int, true>
     */
    private static function relevantSet(array $relevant, int $k): array
    {
        if ($k < 1) {
            throw new InvalidArgumentException("k must be at least 1, got {$k}.");
        }
        if ($relevant === []) {
            throw new InvalidArgumentException('A query without a relevant listing has no defined recall.');
        }

        return array_fill_keys($relevant, true);
    }

    /**
     * @param  list<int>  $ranked
     * @return list<int>
     */
    private static function top(array $ranked, int $k): array
    {
        return array_slice($ranked, 0, $k);
    }

    /**
     * @param  list<int>  $top
     * @param  array<int, true>  $relevant
     */
    private static function hits(array $top, array $relevant): int
    {
        return count(array_filter($top, static fn (int $id): bool => isset($relevant[$id])));
    }
}
