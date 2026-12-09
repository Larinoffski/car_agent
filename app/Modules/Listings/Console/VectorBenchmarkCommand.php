<?php

namespace App\Modules\Listings\Console;

use App\Modules\Listings\Models\Listing;
use App\Shared\Embedding\Embedder;
use App\Shared\VectorStore\PgvectorStore;
use App\Shared\VectorStore\VectorMatch;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Measures the HNSW index of listings.embedding against exact search over the same vectors (docs/vector-search.md).
 * It drops and rebuilds the index, so it runs only locally and always leaves the index with the default parameters.
 */
class VectorBenchmarkCommand extends Command
{
    private const string INDEX = 'listings_embedding_hnsw';

    private const int K = 10;

    private const array EF_SEARCH = [10, 40, 100, 200];

    /** @var list<array{m: int, ef_construction: int}> The first entry is replaced by the configured default. */
    private const array ALTERNATIVE_BUILDS = [
        ['m' => 8, 'ef_construction' => 32],
        ['m' => 32, 'ef_construction' => 128],
    ];

    private const array ITERATIVE_MODES = ['off', 'relaxed_order', 'strict_order'];

    protected $signature = 'listings:vector-benchmark
        {--queries=100 : Number of queries drawn from the listings}
        {--force : Run outside local and testing}';

    protected $description = 'Measure HNSW recall, latency, build cost and filtered search against exact search';

    /** @var array<string, array{table: string, key: string, column: string}> */
    private array $collections = [];

    public function handle(DatabaseManager $db, Embedder $embedder): int
    {
        $queryCount = filter_var($this->option('queries'), FILTER_VALIDATE_INT);

        if ($queryCount === false || $queryCount < 1) {
            $this->error('--queries must be an integer of at least 1.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->laravel->environment(['local', 'testing'])) {
            $this->error('This rebuilds the HNSW index; outside local and testing it needs --force.');

            return self::FAILURE;
        }

        $embedded = Listing::query()->whereNotNull('embedding')->count();

        if ($embedded === 0) {
            $this->error('No listing is embedded; run listings:embed first.');

            return self::FAILURE;
        }

        /** @var array<string, array{table: string, key: string, column: string}> $collections */
        $collections = config('vector.collections');
        $this->collections = $collections;
        $default = ['m' => config()->integer('vector.pgvector.hnsw.m'), 'ef_construction' => config()->integer('vector.pgvector.hnsw.ef_construction')];

        $queries = $this->queries($embedder, $embedded, $queryCount);
        $this->line(sprintf(
            '# Vector search benchmark: %d embedded listings, %d queries, top %d, model %s, %d dimensions',
            $embedded, count($queries), self::K, $embedder->model(), $embedder->dimensions(),
        ));
        $this->line('');

        try {
            $this->recallAndBuilds($db, $queries, $default);
            // The default index is in place now: the filtered case runs on it.
            $this->filtered($db, $queries, $default);
        } finally {
            $this->ensureIndex($db, $default);
        }

        return self::SUCCESS;
    }

    /**
     * Query vectors from natural text: the title of every n-th listing plus the first words of its description.
     *
     * @return list<list<float>>
     */
    private function queries(Embedder $embedder, int $embedded, int $count): array
    {
        $step = max(1, intdiv($embedded, $count));
        $texts = [];

        Listing::query()->select(['id', 'title', 'description'])->whereNotNull('embedding')->orderBy('id')
            ->get()
            ->each(function (Listing $listing, int $i) use ($step, $count, &$texts): void {
                if ($i % $step === 0 && count($texts) < $count) {
                    $words = preg_split('/\s+/', trim($listing->description)) ?: [];
                    $texts[] = $listing->title.' '.implode(' ', array_slice($words, 0, 10));
                }
            });

        return array_values(array_filter(
            $embedder->embed($texts),
            static fn (array $vector): bool => array_filter($vector, static fn (float $v): bool => $v !== 0.0) !== [],
        ));
    }

    /**
     * @param  list<list<float>>  $queries
     * @param  array{m: int, ef_construction: int}  $default
     */
    private function recallAndBuilds(DatabaseManager $db, array $queries, array $default): void
    {
        // Exact answers do not depend on the index, so they are computed once, with the index switched off.
        $exact = [];
        $exactMs = [];
        foreach ($queries as $i => $vector) {
            $started = hrtime(true);
            $exact[$i] = $this->exactScores($db, $vector, []);
            $exactMs[] = (float) (hrtime(true) - $started) / 1e6;
        }

        $builds = [...self::ALTERNATIVE_BUILDS, $default];
        $recallRows = [];
        $buildRows = [];

        foreach ($builds as $build) {
            $buildSeconds = $this->rebuild($db, $build);
            $buildRows[] = [$this->label($build, $default), sprintf('%.1f', $buildSeconds), $this->indexSize($db)];

            foreach (self::EF_SEARCH as $efSearch) {
                $store = $this->store($db, $efSearch, 'off');
                // One untimed pass warms the caches for this index and setting.
                foreach ($queries as $vector) {
                    $store->nearest('listings', $vector, self::K);
                }

                $recalls = [];
                $latencies = [];
                foreach ($queries as $i => $vector) {
                    $started = hrtime(true);
                    $found = $store->nearest('listings', $vector, self::K);
                    $latencies[] = (float) (hrtime(true) - $started) / 1e6;
                    $recalls[] = $this->recall($exact[$i], $found);
                }

                $recallRows[] = [$this->label($build, $default), (string) $efSearch, sprintf('%.3f', (float) array_sum($recalls) / (float) count($recalls)), $this->ms($this->median($latencies)), $this->ms($this->percentile($latencies, 95))];
            }
        }

        $this->line('## Recall and latency by index build and ef_search');
        $this->line('');
        $this->markdownTable(['index build', 'ef_search', 'recall@10', 'median ms', 'p95 ms'], $recallRows);
        $this->line('');
        $this->line(sprintf('Exact search (sequential scan, no index): median %s ms, p95 %s ms.', $this->ms($this->median($exactMs)), $this->ms($this->percentile($exactMs, 95))));
        $this->line('');
        $this->line('## Index build');
        $this->line('');
        $this->markdownTable(['index build', 'build time s', 'index size'], $buildRows);
        $this->line('');
    }

    /**
     * @param  list<list<float>>  $queries
     * @param  array{m: int, ef_construction: int}  $default
     */
    private function filtered(DatabaseManager $db, array $queries, array $default): void
    {
        [$make, $bodyType, $matching] = $this->selectiveFilter($db);
        $filter = ['status' => 'active', 'make' => $make, 'body_type' => $bodyType];
        $efSearch = config()->integer('vector.pgvector.ef_search');
        $exact = [];
        $exactMs = [];
        foreach ($queries as $i => $vector) {
            $started = hrtime(true);
            $exact[$i] = $this->exactScores($db, $vector, $filter);
            $exactMs[] = (float) (hrtime(true) - $started) / 1e6;
        }

        $rows = [];
        foreach (self::ITERATIVE_MODES as $mode) {
            $store = $this->store($db, $efSearch, $mode);
            foreach ($queries as $vector) {
                $store->nearest('listings', $vector, self::K, $filter);
            }

            $returned = [];
            $recalls = [];
            $latencies = [];
            foreach ($queries as $i => $vector) {
                $started = hrtime(true);
                $found = $store->nearest('listings', $vector, self::K, $filter);
                $latencies[] = (float) (hrtime(true) - $started) / 1e6;
                $returned[] = count($found);
                $recalls[] = $this->recall($exact[$i], $found);
            }

            $rows[] = [$mode, sprintf('%.2f', (float) array_sum($returned) / (float) count($returned)), (string) min([...$returned, self::K]), sprintf('%.3f', (float) array_sum($recalls) / (float) count($recalls)), $this->ms($this->median($latencies)), $this->ms($this->percentile($latencies, 95))];
        }

        $this->line(sprintf('## Filtered search: make = %s, body_type = %s, status = active (%d matching rows), limit %d, ef_search %d, index %s', $make, $bodyType, $matching, self::K, $efSearch, $this->label($default, $default)));
        $this->line('');
        $rows[] = ['exact (sequential scan)', (string) self::K, (string) self::K, '1.000', $this->ms($this->median($exactMs)), $this->ms($this->percentile($exactMs, 95))];
        $this->markdownTable(['iterative_scan', 'rows returned (mean)', 'rows returned (min)', 'recall@10', 'median ms', 'p95 ms'], $rows);
        $this->line('');
    }

    /**
     * The make and body type whose active, embedded listings come closest to 1 % of all of them.
     *
     * @return array{string, string, int}
     */
    private function selectiveFilter(DatabaseManager $db): array
    {
        $rows = $db->select(
            "SELECT make, body_type, count(*) AS n FROM listings WHERE embedding IS NOT NULL AND status = 'active'
             GROUP BY make, body_type ORDER BY abs(count(*) - (SELECT count(*) / 100.0 FROM listings WHERE embedding IS NOT NULL AND status = 'active')), make, body_type LIMIT 1"
        );

        if ($rows === []) {
            throw new RuntimeException('No active embedded listing to build a filter from.');
        }

        /** @var object{make: string, body_type: string, n: int|string} $row */
        $row = $rows[0];

        return [$row->make, $row->body_type, (int) $row->n];
    }

    private function store(DatabaseManager $db, int $efSearch, string $iterativeScan): PgvectorStore
    {
        return new PgvectorStore($db, $this->collections, $efSearch, $iterativeScan);
    }

    /**
     * Cosine similarities of the exact top K, best first: the same expression PgvectorStore selects as the score.
     *
     * @param  list<float>  $vector
     * @param  array<string, string>  $filter
     * @return list<float>
     */
    private function exactScores(DatabaseManager $db, array $vector, array $filter): array
    {
        $where = ['embedding IS NOT NULL'];
        $bindings = [];
        foreach ($filter as $column => $value) {
            $where[] = "{$column} = ?";
            $bindings[] = $value;
        }
        $literal = '['.implode(',', $vector).']';
        $sql = 'SELECT 1 - (embedding <=> ?::vector) AS score FROM listings WHERE '.implode(' AND ', $where).' ORDER BY embedding <=> ?::vector LIMIT ?';
        $bindings = [$literal, ...$bindings, $literal, self::K];

        return $db->connection()->transaction(function (Connection $connection) use ($sql, $bindings): array {
            // Without index scans the planner can only read the table in full and sort: exact search.
            $connection->statement('SET LOCAL enable_indexscan = off');

            $plan = json_encode($connection->select('EXPLAIN '.$sql, $bindings), JSON_THROW_ON_ERROR);
            if (str_contains($plan, self::INDEX)) {
                throw new RuntimeException('The exact query still uses the HNSW index; the baseline would not be exact.');
            }

            return array_map(static fn (mixed $score): float => is_numeric($score) ? (float) $score : 0.0, array_column($connection->select($sql, $bindings), 'score'));
        });
    }

    /**
     * Recall that does not punish ties: many listings share one text pattern, so several have exactly the same
     * similarity. A found listing counts when it is at least as close as the exact K-th one.
     *
     * @param  list<float>  $exact
     * @param  list<VectorMatch>  $found
     */
    private function recall(array $exact, array $found): float
    {
        if ($exact === []) {
            return 1.0;
        }

        $threshold = $exact[array_key_last($exact)] - 1e-9;
        $hits = count(array_filter($found, static fn (VectorMatch $match): bool => $match->score >= $threshold));

        return min($hits, count($exact)) / count($exact);
    }

    /**
     * @param  array{m: int, ef_construction: int}  $build
     * @return float Seconds spent in CREATE INDEX.
     */
    private function rebuild(DatabaseManager $db, array $build): float
    {
        $db->statement('DROP INDEX IF EXISTS '.self::INDEX);
        $started = hrtime(true);
        $db->statement(sprintf(
            'CREATE INDEX %s ON listings USING hnsw (embedding vector_cosine_ops) WITH (m = %d, ef_construction = %d)',
            self::INDEX, $build['m'], $build['ef_construction'],
        ));

        return (float) (hrtime(true) - $started) / 1e9;
    }

    /**
     * Puts the default index back unless it is already there (the run was cut short, or never touched it).
     *
     * @param  array{m: int, ef_construction: int}  $default
     */
    private function ensureIndex(DatabaseManager $db, array $default): void
    {
        $definition = $db->scalar('SELECT indexdef FROM pg_indexes WHERE indexname = ?', [self::INDEX]);
        $expected = "WITH (m='{$default['m']}', ef_construction='{$default['ef_construction']}')";

        if (! is_string($definition) || ! str_contains($definition, $expected)) {
            $this->rebuild($db, $default);
        }
    }

    private function indexSize(DatabaseManager $db): string
    {
        $size = $db->scalar('SELECT pg_size_pretty(pg_relation_size(?::regclass))', [self::INDEX]);

        return is_string($size) ? $size : 'unknown';
    }

    /**
     * @param  array{m: int, ef_construction: int}  $build
     * @param  array{m: int, ef_construction: int}  $default
     */
    private function label(array $build, array $default): string
    {
        return sprintf('m=%d, ef_construction=%d%s', $build['m'], $build['ef_construction'], $build === $default ? ' (default)' : '');
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function markdownTable(array $headers, array $rows): void
    {
        $this->line('| '.implode(' | ', $headers).' |');
        $this->line('|'.str_repeat('---|', count($headers)));
        foreach ($rows as $row) {
            $this->line('| '.implode(' | ', $row).' |');
        }
    }

    /**
     * @param  list<float>  $values
     */
    private function median(array $values): float
    {
        sort($values);
        $n = count($values);

        return $n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[intdiv($n, 2) - 1] + $values[intdiv($n, 2)]) / 2.0;
    }

    /**
     * Nearest-rank percentile.
     *
     * @param  list<float>  $values
     */
    private function percentile(array $values, int $percent): float
    {
        sort($values);

        return $values[max(0, (int) ceil((float) $percent / 100.0 * (float) count($values)) - 1)];
    }

    private function ms(float $value): string
    {
        return sprintf('%.2f', $value);
    }
}
