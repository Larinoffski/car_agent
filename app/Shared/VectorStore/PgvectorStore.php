<?php

namespace App\Shared\VectorStore;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Keeps the embedding as a column on the table that owns the row; collections are mapped in config/vector.php.
 */
final class PgvectorStore implements VectorStore
{
    private const array ITERATIVE_SCAN_MODES = ['off', 'relaxed_order', 'strict_order'];

    /**
     * @param  array<string, array{table: string, key: string, column: string}>  $collections
     * @param  int  $efSearch  hnsw.ef_search: candidates kept by one index scan; the defaults are pgvector's own.
     * @param  string  $iterativeScan  hnsw.iterative_scan: whether the scan continues when a filter leaves fewer than LIMIT rows.
     */
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly array $collections,
        private readonly int $efSearch = 40,
        private readonly string $iterativeScan = 'off',
    ) {
        if ($efSearch < 1 || $efSearch > 1000) {
            throw new InvalidArgumentException("hnsw.ef_search must be between 1 and 1000, got {$efSearch}.");
        }

        if (! in_array($iterativeScan, self::ITERATIVE_SCAN_MODES, true)) {
            throw new InvalidArgumentException("Unknown iterative scan mode [{$iterativeScan}]; use one of: ".implode(', ', self::ITERATIVE_SCAN_MODES).'.');
        }
    }

    public function upsert(string $collection, string $key, array $vector): void
    {
        ['table' => $table, 'key' => $keyColumn, 'column' => $column] = $this->collection($collection);

        $literal = $this->literal($vector);
        $updated = $this->guardDimensions(count($vector), fn (): int => $this->db()->update(
            "UPDATE {$this->wrap($table)} SET {$this->wrap($column)} = ?::vector WHERE {$this->wrap($keyColumn)} = ?",
            [$literal, $key],
        ));

        if ($updated === 0) {
            throw new RuntimeException("No row [{$key}] in [{$table}] to store a vector for.");
        }
    }

    public function delete(string $collection, string $key): void
    {
        ['table' => $table, 'key' => $keyColumn, 'column' => $column] = $this->collection($collection);

        $this->db()->update(
            "UPDATE {$this->wrap($table)} SET {$this->wrap($column)} = NULL WHERE {$this->wrap($keyColumn)} = ?",
            [$key],
        );
    }

    public function nearest(string $collection, array $vector, int $limit, array $filter = []): array
    {
        ['table' => $table, 'key' => $keyColumn, 'column' => $column] = $this->collection($collection);

        $embedding = $this->wrap($column);
        $literal = $this->literal($vector);

        $where = ["{$embedding} IS NOT NULL"];
        $bindings = [$literal];
        foreach ($filter as $name => $value) {
            $where[] = $this->wrap($name).' = ?';
            $bindings[] = $value;
        }
        $bindings[] = $literal;
        $bindings[] = $limit;

        $rows = $this->guardDimensions(count($vector), fn (): array => $this->withScanSettings(fn (Connection $db): array => $db->select(
            "SELECT {$this->wrap($keyColumn)}::text AS key, 1 - ({$embedding} <=> ?::vector) AS score "
            ."FROM {$this->wrap($table)} WHERE ".implode(' AND ', $where)
            ." ORDER BY {$embedding} <=> ?::vector LIMIT ?",
            $bindings,
        )));

        $matches = [];
        foreach ($rows as $row) {
            /** @var object{key: string, score: float|string} $row */
            $matches[] = new VectorMatch($row->key, (float) $row->score);
        }

        // relaxed_order may hand rows over slightly out of order, and the hashing embedder produces many equal
        // scores, so rows are ordered here: score, then key (numerically when both keys are numbers), which makes
        // identical requests answer in the same order. This fixes the order of the returned set, not the set:
        // with relaxed_order LIMIT takes the first N rows the scan emitted, which may not be the N closest.
        usort($matches, static fn (VectorMatch $a, VectorMatch $b): int => $b->score <=> $a->score
            ?: (is_numeric($a->key) && is_numeric($b->key) ? (float) $a->key <=> (float) $b->key : strcmp($a->key, $b->key)));

        return $matches;
    }

    /**
     * Runs $query in a transaction with the HNSW query-time settings applied to it. An HNSW scan filters after
     * it collects candidates, so a selective filter can leave fewer than LIMIT rows; the settings are set per
     * query with set_config(..., true): transaction-local, so they never reach the next user of a pooled or
     * long-lived connection. Every query that scans the HNSW index goes through here (ADR 0044).
     *
     * @template T
     *
     * @param  callable(Connection): T  $query
     * @return T
     */
    public function withScanSettings(callable $query): mixed
    {
        return $this->db()->transaction(function (Connection $db) use ($query): mixed {
            $db->select("SELECT set_config('hnsw.ef_search', ?, true), set_config('hnsw.iterative_scan', ?, true)", [(string) $this->efSearch, $this->iterativeScan]);

            return $query($db);
        });
    }

    /**
     * Where a collection lives, from config/vector.php: the one source for every query on the vector column.
     *
     * @return array{table: string, key: string, column: string}
     */
    public function collection(string $name): array
    {
        return $this->collections[$name]
            ?? throw new InvalidArgumentException("Vector collection [{$name}] is not configured in config/vector.php.");
    }

    /**
     * Resolved per use: the manager hands out the current connection, so a worker that purged or reconnected
     * never talks through a stale one.
     */
    private function db(): Connection
    {
        return $this->database->connection();
    }

    public function wrap(string $identifier): string
    {
        return $this->db()->getQueryGrammar()->wrap($identifier);
    }

    /**
     * Runs a query and turns pgvector's dimension error into an InvalidArgumentException.
     *
     * @template T
     *
     * @param  callable(): T  $query
     * @return T
     */
    public function guardDimensions(int $given, callable $query): mixed
    {
        try {
            return $query();
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'dimensions')) {
                throw new InvalidArgumentException("The vector has {$given} dimensions, which does not match the column.", 0, $e);
            }

            throw $e;
        }
    }

    /**
     * The text form pgvector reads (`[0.1,0.2]`), to bind with a `?::vector` cast. Cosine distance is
     * undefined (NaN) for a zero vector, so such input is rejected here, not stored.
     *
     * @param  list<float>  $vector
     */
    public function literal(array $vector): string
    {
        if ($vector === []) {
            throw new InvalidArgumentException('The vector is empty.');
        }
        foreach ($vector as $value) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('The vector contains NaN or infinity.');
            }
        }
        if (array_filter($vector, static fn (float $value): bool => $value !== 0.0) === []) {
            throw new InvalidArgumentException('The vector is all zeros: its cosine distance is undefined.');
        }

        return '['.implode(',', $vector).']';
    }
}
