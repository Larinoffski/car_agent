<?php

use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Search\ListingSearchHit;
use App\Modules\Listings\Search\ListingVectorSearch;
use Illuminate\Support\Facades\DB;

// runEmbed() comes from EmbedListingsJobTest.php.

/**
 * Creates an active listing whose description is made of the given words and embeds it with the real fake embedder.
 *
 * @param  array<string, mixed>  $attributes
 */
function embeddedListing(string $words, array $attributes = []): Listing
{
    $listing = Listing::factory()->create([
        'title' => 'Car',
        'make' => 'Make',
        'model' => 'Model',
        'description' => $words,
        ...$attributes,
    ]);
    runEmbed([$listing->id]);

    return $listing;
}

/** @return list<int> */
function hitIds(string $query, int $limit = 10, array $filters = []): array
{
    return array_map(fn (ListingSearchHit $hit) => $hit->listing->id, app(ListingVectorSearch::class)->search($query, $limit, $filters));
}

it('ranks the listing that shares the words of the query first, with scores in 0..1', function () {
    embeddedListing('alpha bravo charlie');
    $best = embeddedListing('zephyr quasar nebula');
    embeddedListing('delta echo foxtrot');

    $hits = app(ListingVectorSearch::class)->search('zephyr quasar', 10);

    expect($hits)->toHaveCount(3)
        ->and($hits[0])->toBeInstanceOf(ListingSearchHit::class)
        ->and($hits[0]->listing->id)->toBe($best->id)
        ->and($hits[0]->score)->toBeGreaterThan($hits[1]->score)
        ->and($hits[1]->score)->toBeGreaterThanOrEqual($hits[2]->score);

    foreach ($hits as $hit) {
        expect($hit->score)->toBeGreaterThanOrEqual(0.0)->toBeLessThanOrEqual(1.0);
    }
});

it('returns active listings only', function () {
    $active = embeddedListing('zephyr quasar');
    embeddedListing('zephyr quasar nebula', ['status' => 'sold']);

    expect(hitIds('zephyr quasar nebula'))->toBe([$active->id]);
});

it('does not return listings that have no embedding yet', function () {
    $embedded = embeddedListing('zephyr quasar');
    Listing::factory()->create(['description' => 'zephyr quasar nebula']);

    expect(hitIds('zephyr quasar nebula'))->toBe([$embedded->id]);
});

it('limits the result', function () {
    foreach (range(1, 5) as $i) {
        embeddedListing("zephyr quasar number{$i}");
    }

    expect(hitIds('zephyr quasar', 3))->toHaveCount(3);
});

it('filters by each supported attribute', function (string $filter, mixed $match, mixed $other) {
    $wanted = embeddedListing('zephyr quasar', [$filter => $match]);
    embeddedListing('zephyr quasar', [$filter => $other]);

    expect(hitIds('zephyr quasar', 10, [$filter => $match]))->toBe([$wanted->id]);
})->with([
    'make' => ['make', 'Toyota', 'Honda'],
    'model' => ['model', 'RAV4', 'Civic'],
    'body_type' => ['body_type', 'suv', 'sedan'],
    'transmission' => ['transmission', 'manual', 'automatic'],
    'fuel_type' => ['fuel_type', 'electric', 'diesel'],
]);

it('filters by dealer', function () {
    [$one, $two] = [Dealer::factory()->create(), Dealer::factory()->create()];
    $wanted = embeddedListing('zephyr quasar', ['dealer_id' => $one->id]);
    embeddedListing('zephyr quasar', ['dealer_id' => $two->id]);

    expect(hitIds('zephyr quasar', 10, ['dealer_id' => $one->id]))->toBe([$wanted->id]);
});

it('combines filters with AND', function () {
    $wanted = embeddedListing('zephyr quasar', ['make' => 'Toyota', 'body_type' => 'suv']);
    embeddedListing('zephyr quasar', ['make' => 'Toyota', 'body_type' => 'sedan']);
    embeddedListing('zephyr quasar', ['make' => 'Honda', 'body_type' => 'suv']);

    expect(hitIds('zephyr quasar', 10, ['make' => 'Toyota', 'body_type' => 'suv']))->toBe([$wanted->id]);
});

it('returns nothing, not an error, for a query without word tokens', function (string $query) {
    embeddedListing('zephyr quasar');

    expect(app(ListingVectorSearch::class)->search($query, 10))->toBe([]);
})->with(['punctuation' => '!!! ???', 'symbols' => '-- ++ __']);

it('loads the dealers of all hits with one query', function () {
    foreach (range(1, 5) as $i) {
        embeddedListing("zephyr quasar number{$i}");
    }
    DB::enableQueryLog();

    $hits = app(ListingVectorSearch::class)->search('zephyr quasar', 10);
    $dealerQueries = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'from "dealers"'));

    expect($hits)->toHaveCount(5)
        ->and($dealerQueries)->toHaveCount(1);
    foreach ($hits as $hit) {
        expect($hit->listing->relationLoaded('dealer'))->toBeTrue();
    }
});
