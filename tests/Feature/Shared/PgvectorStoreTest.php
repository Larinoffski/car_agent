<?php

use App\Shared\VectorStore\PgvectorStore;
use App\Shared\VectorStore\VectorMatch;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::statement('CREATE TEMPORARY TABLE vector_items (id bigint PRIMARY KEY, kind text NOT NULL, embedding vector(3))');
    DB::table('vector_items')->insert([
        ['id' => 1, 'kind' => 'a', 'embedding' => null],
        ['id' => 2, 'kind' => 'a', 'embedding' => null],
        ['id' => 3, 'kind' => 'b', 'embedding' => null],
        ['id' => 4, 'kind' => 'a', 'embedding' => null],
    ]);

    $this->store = new PgvectorStore(app('db'), [
        'items' => ['table' => 'vector_items', 'key' => 'id', 'column' => 'embedding'],
    ]);
    $this->store->upsert('items', '1', [1.0, 0.0, 0.0]);
    $this->store->upsert('items', '2', [0.9, 0.1, 0.0]);
    $this->store->upsert('items', '3', [0.8, 0.2, 0.0]);
    // Row 4 has no vector yet.
});

afterEach(fn () => DB::statement('DROP TABLE IF EXISTS vector_items'));

it('orders the nearest matches by cosine similarity', function () {
    $matches = $this->store->nearest('items', [1.0, 0.0, 0.0], 10);

    expect($matches)->toHaveCount(3)
        ->each->toBeInstanceOf(VectorMatch::class)
        ->and(array_map(fn (VectorMatch $m) => $m->key, $matches))->toBe(['1', '2', '3'])
        ->and($matches[0]->score)->toEqualWithDelta(1.0, 1e-6)
        ->and($matches[1]->score)->toBeLessThan($matches[0]->score)
        ->and($matches[2]->score)->toBeLessThan($matches[1]->score);
});

it('limits the result', function () {
    expect($this->store->nearest('items', [1.0, 0.0, 0.0], 2))->toHaveCount(2);
});

it('filters by column equality', function () {
    $matches = $this->store->nearest('items', [1.0, 0.0, 0.0], 10, ['kind' => 'b']);

    expect(array_map(fn (VectorMatch $m) => $m->key, $matches))->toBe(['3']);
});

it('replaces the vector on a second upsert', function () {
    $this->store->upsert('items', '3', [0.0, 1.0, 0.0]);

    $matches = $this->store->nearest('items', [0.0, 1.0, 0.0], 1);

    expect($matches[0]->key)->toBe('3')
        ->and($matches[0]->score)->toEqualWithDelta(1.0, 1e-6);
});

it('removes the vector on delete', function () {
    $this->store->delete('items', '1');

    $keys = array_map(fn (VectorMatch $m) => $m->key, $this->store->nearest('items', [1.0, 0.0, 0.0], 10));

    expect($keys)->toBe(['2', '3']);
});

it('refuses an unknown collection and a missing row', function () {
    expect(fn () => $this->store->nearest('nope', [1.0, 0.0, 0.0], 1))->toThrow(InvalidArgumentException::class, 'nope')
        ->and(fn () => $this->store->upsert('items', '99', [1.0, 0.0, 0.0]))->toThrow(RuntimeException::class, '99');
});

it('uses the current connection after a purge, not the one it was resolved with', function () {
    DB::statement('CREATE TABLE vector_items_conn (id bigint PRIMARY KEY, embedding vector(3))');
    try {
        config(['vector.collections' => ['conn' => ['table' => 'vector_items_conn', 'key' => 'id', 'column' => 'embedding']]]);
        app()->forgetInstance(VectorStore::class);
        $store = app(VectorStore::class);

        // What a long-lived worker does after a lost connection.
        DB::purge();
        $current = DB::connection();
        $current->enableQueryLog();

        $store->nearest('conn', [1.0, 0.0, 0.0], 1);

        // The scan settings and the search itself, both on the connection the manager hands out now.
        expect($current->getQueryLog())->toHaveCount(2);
    } finally {
        DB::statement('DROP TABLE IF EXISTS vector_items_conn');
    }
});

it('rejects a vector that is empty, non-finite or all zeros', function (array $vector) {
    expect(fn () => $this->store->upsert('items', '1', $vector))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->store->nearest('items', $vector, 1))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [[]],
    'NaN' => [[NAN, 0.0, 0.0]],
    'INF' => [[INF, 0.0, 0.0]],
    'negative INF' => [[-INF, 0.0, 0.0]],
    'all zeros' => [[0.0, 0.0, 0.0]],
]);

it('reports a dimension mismatch as an invalid argument', function () {
    expect(fn () => $this->store->upsert('items', '1', [1.0, 0.0]))->toThrow(InvalidArgumentException::class, 'dimensions')
        ->and(fn () => $this->store->nearest('items', [1.0, 0.0], 1))->toThrow(InvalidArgumentException::class, 'dimensions');
});

it('breaks ties between equal scores by key, numerically, the same way on every call', function () {
    DB::table('vector_items')->insert([
        ['id' => 10, 'kind' => 'a', 'embedding' => null],
        ['id' => 9, 'kind' => 'a', 'embedding' => null],
        ['id' => 100, 'kind' => 'a', 'embedding' => null],
        ['id' => 8, 'kind' => 'a', 'embedding' => null],
    ]);
    foreach ([10, 9, 100, 8] as $id) {
        $this->store->upsert('items', (string) $id, [0.0, 0.0, 1.0]);
    }

    $keys = fn () => array_map(fn (VectorMatch $m) => $m->key, $this->store->nearest('items', [0.0, 0.0, 1.0], 4));

    expect($keys())->toBe(['8', '9', '10', '100'])->and($keys())->toBe($keys());
});
