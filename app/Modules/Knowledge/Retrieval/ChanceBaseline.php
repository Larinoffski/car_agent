<?php

namespace App\Modules\Knowledge\Retrieval;

/**
 * What the metrics are worth for a ranking that knows nothing: the expected value of recall, reciprocal rank,
 * nDCG (the formulas of App\Shared\Retrieval\RetrievalMetrics) and document hit over a uniformly random ranking of
 * the chunks that pass the filters. A question scoped to a handful of chunks scores well by chance, so the
 * numbers of the real modes mean something only next to these (docs/rag.md).
 */
final class ChanceBaseline
{
    /**
     * @param  int  $pool  Chunks that pass the question's filters.
     * @param  int  $relevant  Relevant passages among them (0 when the chunking left no chunk with the whole answer).
     * @param  int  $documentChunks  Chunks of the relevant documents among the pool.
     * @return array{recall: float, rr: float, ndcg: float, documentHit: float}
     */
    public static function expected(int $pool, int $relevant, int $documentChunks, int $k): array
    {
        $k = min($k, $pool);
        $documentHit = $documentChunks <= 0 ? 0.0 : 1.0 - self::choose($pool - $documentChunks, $k) / self::choose($pool, $k);

        if ($relevant <= 0) {
            return ['recall' => 0.0, 'rr' => 0.0, 'ndcg' => 0.0, 'documentHit' => $documentHit];
        }

        // Each rank holds a relevant chunk with probability relevant / pool; the first relevant one sits at rank i
        // when the i - 1 before it are not.
        $dcg = 0.0;
        $rr = 0.0;
        $noneBefore = 1.0;
        for ($i = 1; $i <= $k; $i++) {
            $atRank = (float) $relevant / (float) $pool;
            $dcg += $atRank / log($i + 1, 2);
            $rr += $noneBefore * ((float) $relevant / (float) ($pool - $i + 1)) / (float) $i;
            $noneBefore *= (float) ($pool - $relevant - ($i - 1)) / (float) ($pool - ($i - 1));
        }

        $ideal = 0.0;
        for ($i = 1; $i <= min($k, $relevant); $i++) {
            $ideal += 1.0 / log($i + 1, 2);
        }

        return [
            'recall' => ((float) ($k * $relevant) / (float) $pool) / (float) min($k, $relevant),
            'rr' => $rr,
            'ndcg' => $dcg / $ideal,
            'documentHit' => $documentHit,
        ];
    }

    private static function choose(int $n, int $k): float
    {
        if ($k < 0 || $k > $n) {
            return 0.0;
        }

        $result = 1.0;
        for ($i = 1; $i <= $k; $i++) {
            $result *= (float) ($n - $k + $i) / (float) $i;
        }

        return $result;
    }
}
