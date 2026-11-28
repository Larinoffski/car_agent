<?php

namespace App\Modules\Listings\Search;

use App\Shared\VectorStore\PgvectorStore;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Hybrid search computed in PostgreSQL, in one statement (ADR 0045): a full-text list and a vector list, each the
 * top `candidates` active listings that pass the filters, fused with Reciprocal Rank Fusion,
 * score = sum of 1 / (k + rank) over the lists a listing is in, ties broken by id.
 *
 * It is PostgreSQL-specific by design: the vector list reads the pgvector column directly, so it needs the
 * pgvector store (ADR 0022: an option without an implementation fails loudly). A query without full-text
 * terms is answered from the vector list alone, one whose embedding is a zero vector from the full-text list
 * alone, and one that is both gets an empty result.
 */
final class ListingHybridSearch
{
    public function __construct(
        private readonly Connection $db,
        private readonly VectorStore $vectors,
        private readonly ListingQueryVector $queryVector,
        private readonly FullTextQuery $textQuery,
        private readonly ListingHitLoader $hits,
        private readonly int $candidates,
        private readonly int $rrfK,
    ) {
        if ($candidates < 1 || $rrfK < 1) {
            throw new InvalidArgumentException("Hybrid search needs candidates >= 1 and rrf_k >= 1, got {$candidates} and {$rrfK}.");
        }
    }

    /**
     * @param  array<string, string|int>  $filters  Column => value, see ListingSearchFilters.
     * @return list<ListingSearchHit> Scored by RRF: at most 2 / (k + 1), far below 1.
     */
    public function search(string $query, int $limit, array $filters = []): array
    {
        if (! $this->vectors instanceof PgvectorStore) {
            throw new RuntimeException('Hybrid search is computed in PostgreSQL and needs VECTOR_STORE=pgvector; the bound store is '.$this->vectors::class.' (ADR 0045).');
        }

        [$where, $filterBindings] = ListingSearchFilters::sql(ListingSearchFilters::forActiveListings($filters));
        $vector = $this->queryVector->of($query);

        // Full-text list. An empty tsquery matches nothing, so a query without terms gives an empty list.
        $lists = ['SELECT id, rnk FROM text_ranked'];
        $ctes = [
            'q AS (SELECT '.$this->textQuery->sql().' AS query)',
            'text_ranked AS (SELECT id, row_number() OVER (ORDER BY score DESC, id) AS rnk FROM ('
                .'SELECT id, ts_rank(search_vector, q.query) AS score FROM listings, q '
                ."WHERE search_vector @@ q.query{$where} ORDER BY score DESC, id LIMIT ?) AS t)",
        ];
        $bindings = [...$this->textQuery->bindings($query), ...$filterBindings, $this->candidates];

        if ($vector !== null) {
            // The inner query orders by the bare distance so the HNSW index can serve it; the outer one adds the id.
            // Table, key and column come from the same mapping PgvectorStore uses, so both read one column.
            ['table' => $table, 'key' => $key, 'column' => $column] = $this->vectors->collection('listings');
            [$table, $key, $column] = [$this->vectors->wrap($table), $this->vectors->wrap($key), $this->vectors->wrap($column)];
            $literal = $this->vectors->literal($vector);
            $lists[] = 'SELECT id, rnk FROM vector_ranked';
            $ctes[] = 'vector_ranked AS (SELECT id, row_number() OVER (ORDER BY dist, id) AS rnk FROM ('
                ."SELECT {$key} AS id, {$column} <=> ?::vector AS dist FROM {$table} WHERE {$column} IS NOT NULL{$where} "
                ."ORDER BY {$column} <=> ?::vector LIMIT ?) AS v)";
            $bindings = [...$bindings, $literal, ...$filterBindings, $literal, $this->candidates];
        }

        $sql = 'WITH '.implode(', ', $ctes)
            .' SELECT id, sum(1.0::float8 / (? + rnk)) AS score FROM ('.implode(' UNION ALL ', $lists).') AS ranked '
            .'GROUP BY id ORDER BY score DESC, id LIMIT ?';
        $bindings = [...$bindings, $this->rrfK, $limit];

        $rows = $vector === null
            ? $this->db->select($sql, $bindings)
            : $this->vectors->guardDimensions(count($vector), fn (): array => $this->vectors->withScanSettings(fn (Connection $db): array => $db->select($sql, $bindings)));

        $scores = [];
        foreach ($rows as $row) {
            /** @var object{id: int, score: float|string} $row */
            $scores[(int) $row->id] = (float) $row->score;
        }

        return $this->hits->load($scores);
    }
}
