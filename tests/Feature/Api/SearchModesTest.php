<?php

use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Support\Facades\DB;

// runEmbed() comes from EmbedListingsJobTest.php.

/**
 * @param  array<string, mixed>  $attributes
 */
function modeListing(string $words, array $attributes = [], bool $embed = true): Listing
{
    $listing = Listing::factory()->create(['title' => 'Car', 'make' => 'Make', 'model' => 'Model', 'description' => $words, ...$attributes]);
    if ($embed) {
        runEmbed([$listing->id]);
    }

    return $listing;
}

/** @return list<int> */
function modeIds(string $uri): array
{
    return array_column(test()->getJson($uri)->assertOk()->assertValidResponse(200)->json('data'), 'id');
}

it('answers in hybrid mode by default and says so in meta.mode', function () {
    $listing = modeListing('zephyr quasar');

    $default = $this->getJson('/api/v1/listings/search?q=zephyr+quasar')->assertOk()->assertValidResponse(200);
    $explicit = $this->getJson('/api/v1/listings/search?q=zephyr+quasar&mode=hybrid')->assertOk()->assertValidResponse(200);

    expect($default->json('meta.mode'))->toBe('hybrid')
        ->and($default->json())->toBe($explicit->json())
        ->and($default->json('data.0.id'))->toBe($listing->id)
        // Reciprocal Rank Fusion: the best listing of two lists, 1/61 + 1/61.
        ->and($default->json('data.0.score'))->toEqualWithDelta(2 / 61, 1e-9);
});

it('answers each mode with its own score and reports the mode', function (string $mode) {
    modeListing('zephyr quasar');

    $response = $this->getJson("/api/v1/listings/search?q=zephyr+quasar&mode={$mode}")->assertOk()->assertValidResponse(200);

    expect($response->json('meta.mode'))->toBe($mode)
        ->and($response->json('data.0.score'))->toBeFloat()->toBeGreaterThan(0)
        ->and($response->json('data.0.dealer.id'))->toBeInt();
})->with(['fulltext', 'vector', 'hybrid']);

it('finds in fulltext mode what the text contains and in vector mode what the embedding is close to', function () {
    $unembedded = modeListing('zephyr quasar', embed: false);
    $embedded = modeListing('zephyr nebula');

    expect(modeIds('/api/v1/listings/search?q=zephyr&mode=fulltext'))->toBe([$unembedded->id, $embedded->id])
        ->and(modeIds('/api/v1/listings/search?q=zephyr&mode=vector'))->toBe([$embedded->id])
        ->and(modeIds('/api/v1/listings/search?q=zephyr&mode=hybrid'))->toContain($unembedded->id, $embedded->id);
});

it('returns active listings only in every mode', function (string $mode) {
    $active = modeListing('zephyr quasar nebula');
    modeListing('zephyr quasar nebula', ['status' => 'sold']);

    expect(modeIds("/api/v1/listings/search?q=zephyr+quasar+nebula&mode={$mode}"))->toBe([$active->id]);
})->with(['fulltext', 'vector', 'hybrid']);

it('applies each filter in every mode', function (string $mode, string $filter, mixed $match, mixed $other) {
    $wanted = modeListing('zephyr quasar', [$filter => $match]);
    modeListing('zephyr quasar', [$filter => $other]);

    expect(modeIds("/api/v1/listings/search?q=zephyr+quasar&mode={$mode}&{$filter}={$match}"))->toBe([$wanted->id]);
})->with(['fulltext', 'vector', 'hybrid'])->with([
    'make' => ['make', 'Toyota', 'Honda'],
    'model' => ['model', 'RAV4', 'Civic'],
    'body_type' => ['body_type', 'suv', 'sedan'],
    'transmission' => ['transmission', 'manual', 'automatic'],
    'fuel_type' => ['fuel_type', 'plug_in_hybrid', 'diesel'],
]);

it('filters by dealer in every mode', function (string $mode) {
    [$one, $two] = [Dealer::factory()->create(), Dealer::factory()->create()];
    $wanted = modeListing('zephyr quasar', ['dealer_id' => $one->id]);
    modeListing('zephyr quasar', ['dealer_id' => $two->id]);

    expect(modeIds("/api/v1/listings/search?q=zephyr+quasar&mode={$mode}&dealer_id={$one->id}"))->toBe([$wanted->id]);
})->with(['fulltext', 'vector', 'hybrid']);

it('honours limit in every mode', function (string $mode) {
    foreach (range(1, 12) as $i) {
        modeListing("zephyr quasar number{$i}");
    }

    expect(modeIds("/api/v1/listings/search?q=zephyr+quasar&mode={$mode}"))->toHaveCount(10)
        ->and(modeIds("/api/v1/listings/search?q=zephyr+quasar&mode={$mode}&limit=3"))->toHaveCount(3);
})->with(['fulltext', 'vector', 'hybrid']);

it('answers a query without letters or digits with an empty list in every mode', function (string $mode) {
    modeListing('zephyr quasar');

    $this->getJson("/api/v1/listings/search?q=!!!&mode={$mode}")
        ->assertOk()
        ->assertValidResponse(200)
        ->assertExactJson(['data' => [], 'meta' => ['mode' => $mode, 'lang' => 'en']]);
})->with(['fulltext', 'vector', 'hybrid']);

it('rejects an unknown mode with 422', function (string $mode) {
    $this->getJson("/api/v1/listings/search?q=car&mode={$mode}")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors('mode');
})->with(['semantic', 'HYBRID', 'fulltext,vector']);

it('runs the same number of queries whatever the number of hits, in every mode', function (string $mode) {
    $count = function (int $listings) use ($mode): int {
        Listing::query()->delete();
        foreach (range(1, $listings) as $i) {
            modeListing("zephyr quasar number{$i}");
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/v1/listings/search?q=zephyr+quasar&limit=50&mode={$mode}")->assertOk();

        return count(DB::getQueryLog());
    };

    expect($count(3))->toBe($count(12));
})->with(['fulltext', 'vector', 'hybrid']);

it('does not fetch the embedding or the tsvector into a listing, in every mode', function (string $mode) {
    modeListing('zephyr quasar');
    DB::enableQueryLog();

    $response = $this->getJson("/api/v1/listings/search?q=zephyr+quasar&mode={$mode}")->assertOk();

    $hydrating = array_filter(DB::getQueryLog(), fn (array $q) => str_starts_with($q['query'], 'select') && str_contains($q['query'], 'from "listings"'));
    expect($hydrating)->toHaveCount(1);
    foreach ($hydrating as $query) {
        expect($query['query'])->not->toContain('"embedding"')->not->toContain('"search_vector"')->not->toContain('select *');
    }
    expect($response->json('data.0'))->not->toHaveKeys(['embedding', 'search_vector']);
})->with(['fulltext', 'vector', 'hybrid']);

it('fails loudly in hybrid mode when the vector store is not pgvector, and keeps fulltext mode working', function () {
    $listing = modeListing('zephyr quasar');
    config(['vector.store' => 'qdrant']);
    app()->forgetInstance(VectorStore::class);

    $this->getJson('/api/v1/listings/search?q=zephyr&mode=hybrid')
        ->assertStatus(500)
        ->assertValidResponse(500);
    expect(modeIds('/api/v1/listings/search?q=zephyr&mode=fulltext'))->toBe([$listing->id]);
});
