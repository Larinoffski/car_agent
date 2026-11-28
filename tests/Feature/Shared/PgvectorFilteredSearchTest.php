<?php

use App\Shared\VectorStore\PgvectorStore;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Support\Facades\DB;

const FILTERED_ROWS = 3000;
const FILTERED_RARE_EVERY = 75;

/**
 * 3000 pseudo-random 8-dimensional vectors under an HNSW index; every 75th row (40 in all) is 'rare'.
 * A filter on 'rare' matches 1.3 % of the rows, so a scan that stops at ef_search = 40 candidates meets
 * about one matching row.
 */
beforeEach(function () {
    mt_srand(7);

    DB::statement('CREATE TEMPORARY TABLE vector_filtered (id bigint PRIMARY KEY, kind text NOT NULL, embedding vector(8))');
    $rows = [];
    for ($id = 1; $id <= FILTERED_ROWS; $id++) {
        $vector = array_map(fn () => mt_rand(-1000, 1000) / 1000, range(1, 8));
        $rows[] = ['id' => $id, 'kind' => $id % FILTERED_RARE_EVERY === 0 ? 'rare' : 'common', 'embedding' => '['.implode(',', $vector).']'];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('vector_filtered')->insert($chunk);
    }
    DB::statement('CREATE INDEX vector_filtered_hnsw ON vector_filtered USING hnsw (embedding vector_cosine_ops)');
    DB::statement('ANALYZE vector_filtered');

    // Without this the planner may prefer a sequential scan on a table this small, which hides the effect.
    DB::statement('SET enable_seqscan = off');

    $this->collections = ['filtered' => ['table' => 'vector_filtered', 'key' => 'id', 'column' => 'embedding']];
    $this->query = [0.3, -0.2, 0.5, 0.1, -0.6, 0.2, 0.4, -0.1];
});

afterEach(function () {
    DB::statement('RESET enable_seqscan');
    DB::statement('DROP TABLE IF EXISTS vector_filtered');
});

it('returns fewer rows than the limit for a selective filter when iterative scan is off', function () {
    $store = new PgvectorStore(app('db'), $this->collections, efSearch: 40, iterativeScan: 'off');

    expect($store->nearest('filtered', $this->query, 10, ['kind' => 'rare']))->not->toHaveCount(10);
});

it('returns the limit for a selective filter when iterative scan is on', function (string $mode) {
    $store = new PgvectorStore(app('db'), $this->collections, efSearch: 40, iterativeScan: $mode);

    $matches = $store->nearest('filtered', $this->query, 10, ['kind' => 'rare']);

    expect($matches)->toHaveCount(10);
    // The rare rows are the multiples of 75.
    foreach ($matches as $match) {
        expect((int) $match->key % FILTERED_RARE_EVERY)->toBe(0);
    }
})->with(['relaxed_order', 'strict_order']);

it('orders by similarity in every iterative scan mode', function (string $mode) {
    $store = new PgvectorStore(app('db'), $this->collections, efSearch: 40, iterativeScan: $mode);

    // Relaxed order may hand the rows over slightly out of order, so many different queries are tried.
    mt_srand(11);
    foreach (range(1, 60) as $_) {
        $query = array_map(fn () => mt_rand(-1000, 1000) / 1000, range(1, 8));
        $scores = array_map(fn ($match) => $match->score, $store->nearest('filtered', $query, 30, ['kind' => 'rare']));
        $sorted = $scores;
        rsort($sorted);

        expect($scores)->toBe($sorted);
    }
})->with(['relaxed_order', 'strict_order']);

it('applies the settings to one transaction only', function () {
    $store = new PgvectorStore(app('db'), $this->collections, efSearch: 123, iterativeScan: 'strict_order');

    $store->nearest('filtered', $this->query, 5);

    expect(DB::selectOne("SELECT current_setting('hnsw.ef_search') AS value")->value)->toBe('40')
        ->and(DB::selectOne("SELECT current_setting('hnsw.iterative_scan') AS value")->value)->toBe('off')
        ->and(DB::transactionLevel())->toBe(0);
});

it('keeps the settings until the enclosing transaction ends when the caller is in one', function () {
    $store = new PgvectorStore(app('db'), $this->collections, efSearch: 123, iterativeScan: 'strict_order');
    $setting = fn (string $name) => DB::selectOne('SELECT current_setting(?) AS value', [$name])->value;

    DB::beginTransaction();
    try {
        $store->nearest('filtered', $this->query, 5);

        // The inner transaction is a savepoint, so the settings are scoped to the outer one.
        expect($setting('hnsw.ef_search'))->toBe('123')->and($setting('hnsw.iterative_scan'))->toBe('strict_order');
    } finally {
        DB::rollBack();
    }

    expect($setting('hnsw.ef_search'))->toBe('40')->and($setting('hnsw.iterative_scan'))->toBe('off');
});

it('refuses an ef_search outside pgvector\'s 1..1000', function (int $efSearch) {
    expect(fn () => new PgvectorStore(app('db'), $this->collections, efSearch: $efSearch))->toThrow(InvalidArgumentException::class, 'ef_search');
})->with([0, -5, 1001]);

it('accepts the ef_search bounds', function (int $efSearch) {
    expect(new PgvectorStore(app('db'), $this->collections, efSearch: $efSearch))->toBeInstanceOf(PgvectorStore::class);
})->with([1, 1000]);

it('refuses an unknown iterative scan mode', function () {
    expect(fn () => new PgvectorStore(app('db'), $this->collections, iterativeScan: 'sometimes'))
        ->toThrow(InvalidArgumentException::class, 'sometimes');
});

it('wires the settings from config/vector.php', function () {
    config(['vector.pgvector.ef_search' => 77, 'vector.pgvector.iterative_scan' => 'relaxed_order']);
    app()->forgetInstance(VectorStore::class);

    $store = app(VectorStore::class);
    $settings = (fn () => [$this->efSearch, $this->iterativeScan])->call($store);

    expect($settings)->toBe([77, 'relaxed_order']);
});
