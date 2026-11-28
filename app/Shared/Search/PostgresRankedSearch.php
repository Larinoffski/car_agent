<?php

namespace App\Shared\Search;

use App\Shared\Embedding\QueryVector;
use App\Shared\VectorStore\PgvectorStore;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Ranked text search over a table in PostgreSQL, in one statement per search (ADR 0045, 0046): a full-text list,
 * a vector list, or both fused with Reciprocal Rank Fusion, score = sum of 1 / (k + rank) over the lists a row is
 * in, ties broken by key. What the rows are is the caller's business: it gives the SearchSource, the filters as an
 * SQL fragment (see EqualityFilters) and loads the rows for the ids it gets back.
 *
 * The vector and hybrid lists read the pgvector column directly, so they need the pgvector store (ADR 0022: an
 * option without an implementation fails loudly). A query without full-text terms is answered from the vector
 * list alone, one whose embedding is a zero vector from the full-text list alone, and one that is both gets an
 * empty result.
 */
final class PostgresRankedSearch
{
    public function __construct(
        private readonly Connection $db,
        private readonly VectorStore $vectors,
        private readonly QueryVector $queryVector,
        private readonly FullTextQuery $textQuery,
        private readonly int $candidates,
        private readonly int $rrfK,
    ) {
        if ($candidates < 1 || $rrfK < 1) {
            throw new InvalidArgumentException("Ranked search needs candidates >= 1 and rrf_k >= 1, got {$candidates} and {$rrfK}.");
        }
    }

    /**
     * Best text match first, scored by ts_rank (honours the weights of the column): positive, not bounded by 1.
     *
     * @param  string  $where  Conditions each starting with AND.
     * @param  list<string|int>  $bindings
     * @return array<int, float> Key => score, in result order.
     */
    public function fullText(SearchSource $source, string $query, int $limit, string $where = '', array $bindings = []): array
    {
        [$table, $key] = [$this->wrap($source->table), $this->wrap($source->key)];
        $searchVector = 't.'.$this->wrap($source->searchVector);

        // A query with no searchable terms is an empty tsquery, which matches nothing.
        return $this->scores($this->db->select(
            'WITH q AS (SELECT '.$this->textQuery->sql().' AS query) '
            ."SELECT t.{$key} AS id, ts_rank({$searchVector}, q.query) AS score FROM {$table} AS t {$source->joins} CROSS JOIN q "
            ."WHERE {$searchVector} @@ q.query{$where} ORDER BY score DESC, t.{$key} LIMIT ?",
            [...$this->textQuery->bindings($query), ...$bindings, $limit],
        ));
    }

    /**
     * Closest embedding first, scored by cosine similarity clamped to 0..1.
     *
     * @param  string  $where  Conditions each starting with AND.
     * @param  list<string|int>  $bindings
     * @return array<int, float> Key => score, in result order.
     */
    public function vector(SearchSource $source, string $query, int $limit, string $where = '', array $bindings = []): array
    {
        $store = $this->pgvector('Vector search');
        $vector = $this->queryVector->of($query);

        if ($vector === null) {
            return [];
        }

        [$table, $key, $column] = $this->vectorParts($store, $source);
        $literal = $store->literal($vector);

        // The inner query orders by the bare distance so the HNSW index can serve it; the outer one adds the key.
        $sql = "SELECT id, 1 - dist AS score FROM (SELECT t.{$key} AS id, t.{$column} <=> ?::vector AS dist FROM {$table} AS t {$source->joins} "
            ."WHERE t.{$column} IS NOT NULL{$where} ORDER BY t.{$column} <=> ?::vector LIMIT ?) AS v ORDER BY dist, id";

        return $this->scores($store->guardDimensions(count($vector), fn (): array => $store->withScanSettings(
            fn (Connection $db): array => $db->select($sql, [$literal, ...$bindings, $literal, $limit]),
        )), clamp: true);
    }

    /**
     * Both lists, each the top `candidates` rows that pass the filters, fused with Reciprocal Rank Fusion.
     *
     * @param  string  $where  Conditions each starting with AND.
     * @param  list<string|int>  $bindings
     * @return array<int, float> Key => RRF score (at most 2 / (k + 1)), in result order.
     */
    public function hybrid(SearchSource $source, string $query, int $limit, string $where = '', array $bindings = []): array
    {
        $store = $this->pgvector('Hybrid search');
        [$table, $key, $column] = $this->vectorParts($store, $source);
        $searchVector = 't.'.$this->wrap($source->searchVector);
        $vector = $this->queryVector->of($query);

        // Full-text list. An empty tsquery matches nothing, so a query without terms gives an empty list.
        $lists = ['SELECT id, rnk FROM text_ranked'];
        $ctes = [
            'q AS (SELECT '.$this->textQuery->sql().' AS query)',
            'text_ranked AS (SELECT id, row_number() OVER (ORDER BY score DESC, id) AS rnk FROM ('
                ."SELECT t.{$key} AS id, ts_rank({$searchVector}, q.query) AS score FROM {$table} AS t {$source->joins} CROSS JOIN q "
                ."WHERE {$searchVector} @@ q.query{$where} ORDER BY score DESC, t.{$key} LIMIT ?) AS x)",
        ];
        $allBindings = [...$this->textQuery->bindings($query), ...$bindings, $this->candidates];

        if ($vector !== null) {
            // The inner query orders by the bare distance so the HNSW index can serve it; the outer one adds the key.
            $literal = $store->literal($vector);
            $lists[] = 'SELECT id, rnk FROM vector_ranked';
            $ctes[] = 'vector_ranked AS (SELECT id, row_number() OVER (ORDER BY dist, id) AS rnk FROM ('
                ."SELECT t.{$key} AS id, t.{$column} <=> ?::vector AS dist FROM {$table} AS t {$source->joins} WHERE t.{$column} IS NOT NULL{$where} "
                ."ORDER BY t.{$column} <=> ?::vector LIMIT ?) AS v)";
            $allBindings = [...$allBindings, $literal, ...$bindings, $literal, $this->candidates];
        }

        $sql = 'WITH '.implode(', ', $ctes)
            .' SELECT id, sum(1.0::float8 / (? + rnk)) AS score FROM ('.implode(' UNION ALL ', $lists).') AS ranked '
            .'GROUP BY id ORDER BY score DESC, id LIMIT ?';
        $allBindings = [...$allBindings, $this->rrfK, $limit];

        return $this->scores($vector === null
            ? $this->db->select($sql, $allBindings)
            : $store->guardDimensions(count($vector), fn (): array => $store->withScanSettings(fn (Connection $db): array => $db->select($sql, $allBindings))));
    }

    private function pgvector(string $what): PgvectorStore
    {
        if (! $this->vectors instanceof PgvectorStore) {
            throw new RuntimeException("{$what} is computed in PostgreSQL and needs VECTOR_STORE=pgvector; the bound store is ".$this->vectors::class.' (ADR 0045).');
        }

        return $this->vectors;
    }

    /**
     * Table, key and vector column, quoted; the column comes from the same mapping PgvectorStore uses, so every
     * reader of the column agrees on it.
     *
     * @return array{string, string, string}
     */
    private function vectorParts(PgvectorStore $store, SearchSource $source): array
    {
        $collection = $store->collection($source->collection);

        if ($collection['table'] !== $source->table || $collection['key'] !== $source->key) {
            throw new LogicException("Vector collection [{$source->collection}] maps to {$collection['table']}.{$collection['key']}, not to {$source->table}.{$source->key}.");
        }

        return [$store->wrap($source->table), $store->wrap($source->key), $store->wrap($collection['column'])];
    }

    private function wrap(string $identifier): string
    {
        return $this->db->getQueryGrammar()->wrap($identifier);
    }

    /**
     * @param  array<mixed>  $rows
     * @return array<int, float>
     */
    private function scores(array $rows, bool $clamp = false): array
    {
        $scores = [];
        foreach ($rows as $row) {
            /** @var object{id: int|string, score: float|string} $row */
            $score = (float) $row->score;
            $scores[(int) $row->id] = $clamp ? max(0.0, min(1.0, $score)) : $score;
        }

        return $scores;
    }
}
