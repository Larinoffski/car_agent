<?php

use App\Modules\Listings\Jobs\EmbedListings;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Search\ListingSearchHit;
use App\Modules\Listings\Search\ListingVectorSearch;
use Illuminate\Support\Facades\DB;

// Every test of this suite runs in a transaction that is rolled back, and a rolled-back row that was embedded leaves
// its entry in the HNSW index until VACUUM. Searches over the live rows of a later test must not depend on how many
// such entries there are, nor on whether the planner chose the index: tests/Pest.php turns index scans off for them.

it('finds the live rows among many embedded rows that an earlier test rolled back, with the statistics of a vacuumed table', function () {
    DB::beginTransaction();
    Listing::factory()->count(300)->create();
    DB::statement('UPDATE listings SET embedding = ARRAY(SELECT CASE g WHEN 1 THEN 1.0 WHEN 2 THEN (listings.id % 50) / 100.0 ELSE 0.0 END FROM generate_series(1, 256) g)::real[]::vector');
    DB::rollBack();

    // What autovacuum does to the statistics while a suite runs: all rows are dead or uncommitted, so the table looks
    // empty, and a planner that believes it picks the HNSW index for every vector search.
    DB::statement('ANALYZE listings');

    $live = [];
    foreach (['alpha bravo charlie', 'zephyr quasar nebula', 'delta echo foxtrot'] as $words) {
        $listing = Listing::factory()->create(['title' => 'Car', 'make' => 'Make', 'model' => 'Model', 'description' => $words]);
        app()->call([new EmbedListings([$listing->id]), 'handle']);
        $live[] = $listing->id;
    }

    $ids = array_map(fn (ListingSearchHit $hit): int => $hit->listing->id, app(ListingVectorSearch::class)->search('zephyr quasar', 10));

    expect($ids)->toHaveCount(3)->and($ids)->toContain(...$live);
});
