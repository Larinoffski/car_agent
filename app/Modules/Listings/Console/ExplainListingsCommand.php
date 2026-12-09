<?php

namespace App\Modules\Listings\Console;

use App\Modules\Listings\Benchmark\ListEndpointQueryCapture;
use App\Modules\Listings\Benchmark\PlanSummary;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Pagination\Cursor;
use RuntimeException;

/**
 * EXPLAIN (ANALYZE, BUFFERS) of the queries GET /api/v1/listings and GET /api/v1/listings/{id} run, one table row per
 * query (docs/db-performance.md). The SQL is captured from the controller; the runs are in a read-only transaction.
 */
class ExplainListingsCommand extends Command
{
    /** How far into the newest-first order the deep cursor page starts, at most. */
    private const int DEEP_OFFSET = 100000;

    protected $signature = 'db:explain-listings
        {--runs=7 : Timed runs per query; the median time is printed}
        {--force : Run outside local and testing}';

    protected $description = 'Explain the queries of the listings list endpoint: plan, rows read and returned, buffers, median time';

    public function handle(ListEndpointQueryCapture $capture, DatabaseManager $db): int
    {
        $runs = filter_var($this->option('runs'), FILTER_VALIDATE_INT);

        if ($runs === false || $runs < 1) {
            $this->error('--runs must be an integer of at least 1.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->laravel->environment(['local', 'testing'])) {
            $this->error('This runs EXPLAIN ANALYZE, which executes the queries; outside local and testing it needs --force.');

            return self::FAILURE;
        }

        try {
            $queries = [];
            foreach ($this->cases() as $name => [$uri, $parameters]) {
                $queries[$name] = $capture->capture($uri, $parameters);
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(sprintf('# Listings list endpoint: %d listings, %d runs per query, median time', Listing::query()->count(), $runs));
        $this->line('');
        $this->line('| query | plan | rows read | rows returned | buffers hit/read | median ms |');
        $this->line('|---|---|---|---|---|---|');

        // A read-only transaction: whatever the explained SQL was, it could not write.
        $connection = $db->connection();
        $connection->transaction(function () use ($connection, $queries, $runs): void {
            $connection->statement('SET TRANSACTION READ ONLY');

            foreach ($queries as $name => $sql) {
                $summaries = [];
                for ($run = 0; $run <= $runs; $run++) { // the first run warms the cache and is dropped
                    /** @var array<string, mixed> $row */
                    $row = (array) $connection->selectOne('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$sql);
                    $summaries[] = $this->summarise($row);
                }
                array_shift($summaries);
                usort($summaries, fn (PlanSummary $a, PlanSummary $b): int => $a->milliseconds <=> $b->milliseconds);
                $median = $summaries[intdiv(count($summaries), 2)];

                $this->line(sprintf(
                    '| %s | %s | %d | %d | %d/%d | %.3f |',
                    $name, $median->nodes, $median->rowsRead, $median->rowsReturned, $median->bufferHits, $median->bufferReads, $median->milliseconds,
                ));
            }
        });

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $row */
    private function summarise(array $row): PlanSummary
    {
        $plan = json_decode(is_string($row['QUERY PLAN'] ?? null) ? $row['QUERY PLAN'] : '', true);
        if (! is_array($plan) || ! is_array($plan[0] ?? null)) {
            throw new RuntimeException('EXPLAIN returned no plan.');
        }

        /** @var array<string, mixed> $first */
        $first = $plan[0];

        return PlanSummary::fromExplain($first);
    }

    /** @return array<string, array{string, array<string, scalar>}> */
    private function cases(): array
    {
        $deep = Listing::query()->withoutEmbedding()->where('status', ListingStatus::Active)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->offset(self::DEEP_OFFSET)->limit(1)->first();
        // Fewer active listings than the offset: start in the middle instead.
        $deep ??= Listing::query()->withoutEmbedding()->where('status', ListingStatus::Active)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->offset(intdiv(Listing::query()->where('status', ListingStatus::Active)->count(), 2))->limit(1)->first();
        if ($deep === null) {
            throw new RuntimeException('There are no active listings; run listings:seed first.');
        }

        $cursor = (new Cursor(['created_at' => $deep->created_at->format('Y-m-d H:i:s'), 'id' => $deep->id]))->encode();
        $list = '/api/v1/listings';

        return [
            'newest, first page' => [$list, []],
            'deep cursor page' => [$list, ['cursor' => $cursor]],
            'make + model + year range' => [$list, ['make' => 'Toyota', 'model' => 'Corolla', 'year_min' => 2015, 'year_max' => 2022]],
            'make + model + one year' => [$list, ['make' => 'Toyota', 'model' => 'Corolla', 'year_min' => 2012, 'year_max' => 2012]],
            'body type + fuel type' => [$list, ['body_type' => 'suv', 'fuel_type' => 'hybrid']],
            'price range, by price' => [$list, ['price_min' => 2000000, 'price_max' => 2500000, 'sort' => 'price_asc']],
            'mileage_max, newest' => [$list, ['mileage_max' => 40000]],
            'make + body type + transmission' => [$list, ['make' => 'Ford', 'body_type' => 'pickup', 'transmission' => 'automatic']],
            'empty result: make + transmission' => [$list, ['make' => 'Tesla', 'transmission' => 'manual']],
            'one dealer' => [$list, ['dealer_id' => 42]],
            'one dealer, by price' => [$list, ['dealer_id' => 42, 'sort' => 'price_asc']],
            'single listing' => ["{$list}/{$deep->id}", []],
        ];
    }
}
