<?php

use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Search\ListingFullTextSearch;
use App\Modules\Listings\Search\ListingSearchHit;
use Illuminate\Support\Facades\DB;

/**
 * An active, not embedded listing: full-text search does not need an embedding.
 *
 * @param  array<string, mixed>  $attributes
 */
function textListing(string $description, array $attributes = []): Listing
{
    return Listing::factory()->create(['title' => 'Plain title', 'make' => 'Make', 'model' => 'Model', 'description' => $description, ...$attributes]);
}

/**
 * @param  array<string, string|int>  $filters
 * @return list<ListingSearchHit>
 */
function textHits(string $query, int $limit = 10, array $filters = []): array
{
    return app(ListingFullTextSearch::class)->search($query, $limit, $filters);
}

/**
 * @param  array<string, string|int>  $filters
 * @return list<int>
 */
function textHitIds(string $query, int $limit = 10, array $filters = []): array
{
    return array_map(fn (ListingSearchHit $hit): int => $hit->listing->id, textHits($query, $limit, $filters));
}

it('ranks a title match above a model match above a description-only match', function () {
    $description = textListing('zephyr');
    $model = textListing('text', ['model' => 'zephyr']);
    $title = textListing('text', ['title' => 'zephyr']);

    $hits = textHits('zephyr');

    expect(array_map(fn (ListingSearchHit $hit): int => $hit->listing->id, $hits))->toBe([$title->id, $model->id, $description->id])
        ->and($hits[0]->score)->toBeGreaterThan($hits[1]->score)
        ->and($hits[1]->score)->toBeGreaterThan($hits[2]->score)
        ->and($hits[2]->score)->toBeGreaterThan(0.0);
});

it('stems the query like the documents', function () {
    $listing = textListing('Built for towing heavy loads.');

    expect(textHitIds('tow'))->toBe([$listing->id]);
});

it('returns active listings only', function () {
    $active = textListing('zephyr quasar');
    textListing('zephyr quasar nebula', ['status' => 'sold']);

    expect(textHitIds('zephyr quasar'))->toBe([$active->id]);
});

it('finds listings that have no embedding', function () {
    $listing = textListing('zephyr');

    expect($listing->embedding_hash)->toBeNull()
        ->and(textHitIds('zephyr'))->toBe([$listing->id]);
});

it('filters by each supported attribute', function (string $filter, mixed $match, mixed $other) {
    $wanted = textListing('zephyr quasar', [$filter => $match]);
    textListing('zephyr quasar', [$filter => $other]);

    expect(textHitIds('zephyr quasar', 10, [$filter => $match]))->toBe([$wanted->id]);
})->with([
    'make' => ['make', 'Toyota', 'Honda'],
    'model' => ['model', 'RAV4', 'Civic'],
    'body_type' => ['body_type', 'suv', 'sedan'],
    'transmission' => ['transmission', 'manual', 'automatic'],
    'fuel_type' => ['fuel_type', 'electric', 'diesel'],
]);

it('filters by dealer', function () {
    [$one, $two] = [Dealer::factory()->create(), Dealer::factory()->create()];
    $wanted = textListing('zephyr quasar', ['dealer_id' => $one->id]);
    textListing('zephyr quasar', ['dealer_id' => $two->id]);

    expect(textHitIds('zephyr quasar', 10, ['dealer_id' => $one->id]))->toBe([$wanted->id]);
});

it('combines filters with AND', function () {
    $wanted = textListing('zephyr', ['make' => 'Toyota', 'body_type' => 'suv']);
    textListing('zephyr', ['make' => 'Toyota', 'body_type' => 'sedan']);
    textListing('zephyr', ['make' => 'Honda', 'body_type' => 'suv']);

    expect(textHitIds('zephyr', 10, ['make' => 'Toyota', 'body_type' => 'suv']))->toBe([$wanted->id]);
});

it('limits the result', function () {
    foreach (range(1, 5) as $i) {
        textListing("zephyr number{$i}");
    }

    expect(textHitIds('zephyr', 3))->toHaveCount(3);
});

it('orders listings with the same rank by id', function () {
    $first = textListing('zephyr');
    $second = textListing('zephyr');
    $third = textListing('zephyr');

    expect(textHitIds('zephyr'))->toBe([$first->id, $second->id, $third->id]);
});

it('returns nothing, not an error, for a query without searchable terms', function (string $query) {
    textListing('zephyr quasar');

    expect(textHits($query))->toBe([]);
})->with(['punctuation' => '!!! ???', 'stop words' => 'the and of to', 'symbols' => '-- ++ __']);

it('requires every term with the websearch and plain parsers', function (string $parser) {
    config(['search.fulltext.parser' => $parser]);
    $both = textListing('zephyr quasar');
    textListing('zephyr only');

    expect(textHitIds('zephyr quasar'))->toBe([$both->id]);
})->with(['websearch', 'plain']);

it('accepts a listing with any term, and ranks the one with more terms first, with the or parser', function () {
    config(['search.fulltext.parser' => 'or']);
    $one = textListing('zephyr only');
    $both = textListing('zephyr quasar');
    $none = textListing('nothing relevant');

    $ids = textHitIds('zephyr quasar');

    expect($ids)->toBe([$both->id, $one->id])
        ->and($ids)->not->toContain($none->id);
});

it('treats websearch syntax as syntax with the websearch parser and as plain words with the others', function () {
    $zephyr = textListing('zephyr');
    $quasar = textListing('quasar');

    config(['search.fulltext.parser' => 'websearch']);
    expect(textHitIds('zephyr -quasar'))->toBe([$zephyr->id]);

    config(['search.fulltext.parser' => 'or']);
    expect(textHitIds('zephyr -quasar'))->toBe([$zephyr->id, $quasar->id]);
});

it('does not turn query text into tsquery syntax', function (string $parser) {
    config(['search.fulltext.parser' => $parser]);
    textListing('zephyr quasar');

    expect(fn () => textHits("zephyr' & !( | <-> :* quasar"))->not->toThrow(Throwable::class);
    expect(textHitIds('zephyr :* | quasar'))->toBeArray();
})->with(['websearch', 'plain', 'or']);

it('rejects an unknown parser', function () {
    config(['search.fulltext.parser' => 'fancy']);

    expect(fn () => textHits('zephyr'))->toThrow(InvalidArgumentException::class, 'fancy');
});

it('loads the dealers of all hits with one query', function () {
    foreach (range(1, 5) as $i) {
        textListing("zephyr number{$i}");
    }
    DB::enableQueryLog();

    $hits = textHits('zephyr');
    $dealerQueries = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'from "dealers"'));

    expect($hits)->toHaveCount(5)->and($dealerQueries)->toHaveCount(1);
    foreach ($hits as $hit) {
        expect($hit->listing->relationLoaded('dealer'))->toBeTrue();
    }
});

it('never selects the embedding column', function () {
    textListing('zephyr');
    DB::enableQueryLog();

    $hits = textHits('zephyr');

    $listingQueries = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'from "listings"') || str_contains($q['query'], 'FROM listings'));
    expect($listingQueries)->not->toBeEmpty();
    foreach ($listingQueries as $query) {
        expect($query['query'])->not->toContain('"embedding"')->not->toContain('select *');
    }
    expect($hits[0]->listing->getAttributes())->not->toHaveKey('embedding');
});
