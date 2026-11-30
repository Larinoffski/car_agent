<?php

namespace App\Shared\Llm;

/** The nearest-rank percentile: the smallest value such that at least p percent of the values are at or below it. */
final class Percentile
{
    /**
     * @param  list<int>  $values  In any order.
     * @param  int  $p  1 to 100.
     * @return int|null Null for no values.
     */
    public static function nearestRank(array $values, int $p): ?int
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $rank = (int) ceil($p * count($values) / 100);

        return $values[max(1, $rank) - 1];
    }
}
