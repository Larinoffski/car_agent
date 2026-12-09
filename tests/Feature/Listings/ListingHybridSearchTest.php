<?php

use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Search\ListingFullTextSearch;
use App\Modules\Listings\Search\ListingHybridSearch;
use App\Modules\Listings\Search\ListingSearchHit;
use App\Modules\Listings\Search\ListingVectorSearch;
use App\Shared\Embedding\Embedder;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Support\Facades\DB;

// runEmbed() comes from EmbedListingsJobTest.php.

/** An embedder that maps every text to one fixed vector, so a test decides what the query vector is. */
class FixedQueryEmbedder implements Embedder
{
    /** @param  list<float>  $vector */
    public function __construct(private readonly array $vector) {}

    public function embed(array $texts): array
    {
        return array_map(fn (): array => $this->vector, $texts);
    }

    public function dimensions(): int
    {
        return count($this->vector);
    }

    public function model(): string
    {
        return 'fixed';
    }
}

/** The unit vector of the first dimension, or the zero vector, as an embedder would answer. */
function queryVector(bool $zero = false): array
{
    return [$zero ? 0.0 : 1.0, ...array_fill(0, 255, 0.0)];
}

/** Writes the embedding [1, $tilt, 0, ...]: its cosine to queryVector() falls as $tilt grows. */
function tiltedEmbedding(Listing $listing, ?float $tilt): void
{
    $vector = $tilt === null ? null : '['.implode(',', [1.0, $tilt, ...array_fill(0, 254, 0.0)]).']';
    DB::update('UPDATE listings SET embedding = ?::vector WHERE id = ?', [$vector, $listing->id]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function hybridListing(string $words, array $attributes = []): Listing
{
    $listing = Listing::factory()->create(['title' => 'Car', 'make' => 'Make', 'model' => 'Model', 'description' => $words, ...$attributes]);
    runEmbed([$listing->id]);

    return $listing;
}

/**
 * @param  array<string, string|int>  $filters
 * @return list<ListingSearchHit>
 */
function hybridHits(string $query, int $limit = 10, array $filters = []): array
{
    return app(ListingHybridSearch::class)->search($query, $limit, $filters);
}

/**
 * @param  array<string, string|int>  $filters
 * @return list<int>
 */
function hybridIds(string $query, int $limit = 10, array $filters = []): array
{
    return array_map(fn (ListingSearchHit $hit): int => $hit->listing->id, hybridHits($query, $limit, $filters));
}

/**
 * Five listings whose rank in each branch is known by construction, for the query "zephyr quasar" and the
 * query vector queryVector():
 *
 *   listing  full-text rank  vector rank
 *   A        1               3
 *   B        3               1
 *   C        2               2
 *   D        none            4
 *   E        4               none (no embedding)
 *
 * @return array{Listing, Listing, Listing, Listing, Listing}
 */
function rankedCase(): array
{
    // E contains only one of the two terms, so the case needs the OR parser to have it in the full-text list.
    config(['search.fulltext.parser' => 'or']);
    app()->instance(Embedder::class, new FixedQueryEmbedder(queryVector()));

    $a = Listing::factory()->create(['title' => 'zephyr quasar', 'make' => 'Make', 'model' => 'Model', 'description' => 'text']);
    $b = Listing::factory()->create(['title' => 'Car', 'make' => 'Make', 'model' => 'Model', 'description' => 'zephyr quasar']);
    $c = Listing::factory()->create(['title' => 'zephyr', 'make' => 'Make', 'model' => 'Model', 'description' => 'quasar']);
    $d = Listing::factory()->create(['title' => 'Car', 'make' => 'Make', 'model' => 'Model', 'description' => 'text']);
    $e = Listing::factory()->create(['title' => 'Car', 'make' => 'Make', 'model' => 'Model', 'description' => 'zephyr']);

    foreach ([[$a, 0.2], [$b, 0.0], [$c, 0.1], [$d, 0.3], [$e, null]] as [$listing, $tilt]) {
        tiltedEmbedding($listing, $tilt);
    }

    return [$a, $b, $c, $d, $e];
}

it('has the ranks the other tests rely on', function () {
    [$a, $b, $c, $d, $e] = rankedCase();

    expect(array_map(fn (ListingSearchHit $h): int => $h->listing->id, app(ListingFullTextSearch::class)->search('zephyr quasar', 10)))->toBe([$a->id, $c->id, $b->id, $e->id])
        ->and(array_map(fn (ListingSearchHit $h): int => $h->listing->id, app(ListingVectorSearch::class)->search('zephyr quasar', 10)))->toBe([$b->id, $c->id, $a->id, $d->id]);
});

it('fuses the two rankings with Reciprocal Rank Fusion, k = 60 by default', function () {
    [$a, $b, $c, $d, $e] = rankedCase();

    $hits = hybridHits('zephyr quasar');

    // By hand, score = sum of 1 / (60 + rank) over the lists a listing is in:
    //   A: 1/61 + 1/63 = 0.0322664   B: 1/63 + 1/61 = 0.0322664 (tie with A)   C: 1/62 + 1/62 = 0.0322581
    //   D: 1/64 = 0.015625 (vector only)   E: 1/64 = 0.015625 (text only; tie with D)
    // Ties go to the lower id, so A before B and D before E.
    expect(array_map(fn (ListingSearchHit $h): int => $h->listing->id, $hits))->toBe([$a->id, $b->id, $c->id, $d->id, $e->id]);

    $expected = [1 / 61 + 1 / 63, 1 / 63 + 1 / 61, 2 / 62, 1 / 64, 1 / 64];
    foreach ($hits as $i => $hit) {
        expect($hit->score)->toEqualWithDelta($expected[$i], 1e-12);
    }
});

it('uses the configured k', function () {
    config(['search.hybrid.rrf_k' => 1]);
    [$a, $b, $c] = rankedCase();

    // k = 1: A and B: 1/2 + 1/4 = 0.75, C: 1/3 + 1/3 = 0.667.
    $hits = hybridHits('zephyr quasar', 3);

    expect(array_map(fn (ListingSearchHit $h): int => $h->listing->id, $hits))->toBe([$a->id, $b->id, $c->id])
        ->and($hits[0]->score)->toEqualWithDelta(0.75, 1e-12)
        ->and($hits[2]->score)->toEqualWithDelta(2 / 3, 1e-12);
});

it('cuts each list to the configured number of candidates before fusing', function () {
    config(['search.hybrid.candidates' => 1]);
    [$a, $b] = rankedCase();

    // Only the best of each list takes part: A (text) and B (vector), each with 1/61.
    $hits = hybridHits('zephyr quasar');

    expect(array_map(fn (ListingSearchHit $h): int => $h->listing->id, $hits))->toBe([$a->id, $b->id])
        ->and($hits[0]->score)->toEqualWithDelta(1 / 61, 1e-12);
});

it('limits the fused list', function () {
    [$a, $b] = rankedCase();

    expect(hybridIds('zephyr quasar', 2))->toBe([$a->id, $b->id]);
});

it('breaks equal scores by id', function () {
    app()->instance(Embedder::class, new FixedQueryEmbedder(queryVector()));
    // Same text and same vector rank for both would be impossible; two identical listings still get
    // different ranks in each branch, always in id order, so the lower id wins in both.
    $first = Listing::factory()->create(['description' => 'zephyr']);
    $second = Listing::factory()->create(['description' => 'zephyr']);
    tiltedEmbedding($first, 0.5);
    tiltedEmbedding($second, 0.5);

    expect(hybridIds('zephyr'))->toBe([$first->id, $second->id]);
});

it('answers from the vector list alone when the query has no full-text terms', function () {
    $near = hybridListing('the and of');
    hybridListing('quasar nebula');

    $hits = hybridHits('the and');

    expect($hits[0]->listing->id)->toBe($near->id)
        ->and($hits[0]->score)->toEqualWithDelta(1 / 61, 1e-12)
        ->and(array_map(fn (ListingSearchHit $h): int => $h->listing->id, $hits))
        ->toBe(array_map(fn (ListingSearchHit $h): int => $h->listing->id, app(ListingVectorSearch::class)->search('the and', 10)));
});

it('answers from the full-text list alone when the query vector is zero', function () {
    app()->instance(Embedder::class, new FixedQueryEmbedder(queryVector(zero: true)));
    $best = Listing::factory()->create(['title' => 'zephyr', 'description' => 'text']);
    $other = Listing::factory()->create(['title' => 'Car', 'description' => 'zephyr']);

    $hits = hybridHits('zephyr');

    expect(array_map(fn (ListingSearchHit $h): int => $h->listing->id, $hits))->toBe([$best->id, $other->id])
        ->and($hits[0]->score)->toEqualWithDelta(1 / 61, 1e-12)
        ->and($hits[1]->score)->toEqualWithDelta(1 / 62, 1e-12);
});

it('answers a listing that is only in the full-text list when it has no embedding', function () {
    $listing = Listing::factory()->create(['description' => 'zephyr quasar']);

    expect($listing->embedding_hash)->toBeNull()
        ->and(hybridIds('zephyr quasar'))->toBe([$listing->id]);
});

it('returns an empty list, not an error, when both lists are empty', function (string $query) {
    hybridListing('zephyr quasar');

    expect(hybridHits($query))->toBe([]);
})->with(['punctuation' => '!!! ???', 'symbols' => '-- ++ __']);

it('returns an empty list when nothing is stored', function () {
    expect(hybridHits('zephyr'))->toBe([]);
});

it('returns active listings only', function () {
    $active = hybridListing('zephyr quasar');
    hybridListing('zephyr quasar nebula', ['status' => 'sold']);

    expect(hybridIds('zephyr quasar nebula'))->toBe([$active->id]);
});

it('applies each filter to both lists', function (string $filter, mixed $match, mixed $other) {
    $wanted = hybridListing('zephyr quasar', [$filter => $match]);
    // Found by the vector list, by the full-text list, and by both: none may get past the filter.
    hybridListing('zephyr quasar', [$filter => $other]);
    $textOnly = Listing::factory()->create(['description' => 'zephyr quasar', $filter => $other]);
    $vectorOnly = hybridListing('nebula', [$filter => $other]);

    $ids = hybridIds('zephyr quasar', 10, [$filter => $match]);

    expect($ids)->toBe([$wanted->id])->and($ids)->not->toContain($textOnly->id, $vectorOnly->id);
})->with([
    'make' => ['make', 'Toyota', 'Honda'],
    'model' => ['model', 'RAV4', 'Civic'],
    'body_type' => ['body_type', 'suv', 'sedan'],
    'transmission' => ['transmission', 'manual', 'automatic'],
    'fuel_type' => ['fuel_type', 'electric', 'diesel'],
]);

it('filters by dealer in both lists', function () {
    [$one, $two] = [Dealer::factory()->create(), Dealer::factory()->create()];
    $wanted = hybridListing('zephyr quasar', ['dealer_id' => $one->id]);
    hybridListing('zephyr quasar', ['dealer_id' => $two->id]);
    hybridListing('nebula', ['dealer_id' => $two->id]);

    expect(hybridIds('zephyr quasar', 10, ['dealer_id' => $one->id]))->toBe([$wanted->id]);
});

it('combines filters with AND', function () {
    $wanted = hybridListing('zephyr quasar', ['make' => 'Toyota', 'body_type' => 'suv']);
    hybridListing('zephyr quasar', ['make' => 'Toyota', 'body_type' => 'sedan']);
    hybridListing('zephyr quasar', ['make' => 'Honda', 'body_type' => 'suv']);

    expect(hybridIds('zephyr quasar', 10, ['make' => 'Toyota', 'body_type' => 'suv']))->toBe([$wanted->id]);
});

it('applies the HNSW query-time settings to the vector list as the store does', function () {
    config(['vector.pgvector.ef_search' => 77, 'vector.pgvector.iterative_scan' => 'strict_order']);
    app()->forgetInstance(VectorStore::class);
    hybridListing('zephyr quasar');

    // The test runs inside a transaction, so the store's own transaction is a savepoint and its
    // transaction-local settings last until the test's transaction ends.
    hybridHits('zephyr quasar');

    expect(DB::scalar("SELECT current_setting('hnsw.ef_search')"))->toBe('77')
        ->and(DB::scalar("SELECT current_setting('hnsw.iterative_scan')"))->toBe('strict_order');
});

it('refuses to run when the vector store is not pgvector', function (string $store) {
    config(['vector.store' => $store]);
    app()->forgetInstance(VectorStore::class);

    expect(fn () => hybridHits('zephyr'))->toThrow(RuntimeException::class, 'pgvector');
})->with(['elasticsearch', 'qdrant']);

it('loads the dealers of all hits with one query', function () {
    foreach (range(1, 5) as $i) {
        hybridListing("zephyr quasar number{$i}");
    }
    DB::enableQueryLog();

    $hits = hybridHits('zephyr quasar');
    $dealerQueries = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'from "dealers"'));

    expect($hits)->toHaveCount(5)->and($dealerQueries)->toHaveCount(1);
    foreach ($hits as $hit) {
        expect($hit->listing->relationLoaded('dealer'))->toBeTrue();
    }
});

it('never reads the embedding column into a listing', function () {
    hybridListing('zephyr quasar');
    DB::enableQueryLog();

    $hits = hybridHits('zephyr quasar');

    $selects = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'select') && str_contains($q['query'], 'from "listings"'));
    expect($selects)->toHaveCount(1);
    foreach ($selects as $query) {
        expect($query['query'])->not->toContain('"embedding"')->not->toContain('select *');
    }
    expect($hits[0]->listing->getAttributes())->not->toHaveKey('embedding');
});

it('reads the vector column the vector store is configured with, as the vector search does', function () {
    // A second vector column that only some listings have; the collection mapping points at it.
    DB::statement('ALTER TABLE listings ADD COLUMN embedding_alt vector(256)');
    config(['vector.collections.listings.column' => 'embedding_alt']);
    app()->forgetInstance(VectorStore::class);
    app()->instance(Embedder::class, new FixedQueryEmbedder(queryVector()));

    $onAlt = Listing::factory()->create(['description' => 'text']);
    $onDefault = Listing::factory()->create(['description' => 'text']);
    DB::update('UPDATE listings SET embedding_alt = ?::vector WHERE id = ?', ['['.implode(',', queryVector()).']', $onAlt->id]);
    tiltedEmbedding($onDefault, 0.0);

    // Neither listing matches the query text, so only the vector list can return one.
    expect(hybridIds('zephyr'))->toBe([$onAlt->id])
        ->and(array_map(fn (ListingSearchHit $h): int => $h->listing->id, app(ListingVectorSearch::class)->search('zephyr', 10)))->toBe([$onAlt->id]);
});

it('reports a vector of the wrong dimension as the store does', function () {
    app()->instance(Embedder::class, new FixedQueryEmbedder([1.0, 0.0, 0.0]));
    tiltedEmbedding(Listing::factory()->create(['description' => 'zephyr']), 0.1);

    expect(fn () => hybridHits('zephyr'))->toThrow(InvalidArgumentException::class, 'dimensions');
});
