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
    /**
     * @param  array<string, array{table: string, key: string, column: string}>  $collections
     */
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly array $collections,
    ) {}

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

        $rows = $this->guardDimensions(count($vector), fn (): array => $this->db()->select(
            "SELECT {$this->wrap($keyColumn)}::text AS key, 1 - ({$embedding} <=> ?::vector) AS score "
            ."FROM {$this->wrap($table)} WHERE ".implode(' AND ', $where)
            ." ORDER BY {$embedding} <=> ?::vector LIMIT ?",
            $bindings,
        ));

        $matches = [];
        foreach ($rows as $row) {
            /** @var object{key: string, score: float|string} $row */
            $matches[] = new VectorMatch($row->key, (float) $row->score);
        }

        return $matches;
    }

    /**
     * @return array{table: string, key: string, column: string}
     */
    private function collection(string $name): array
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

    private function wrap(string $identifier): string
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
    private function guardDimensions(int $given, callable $query): mixed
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
     * Cosine distance is undefined (NaN) for a zero vector, so such input is rejected here, not stored.
     *
     * @param  list<float>  $vector
     */
    private function literal(array $vector): string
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
