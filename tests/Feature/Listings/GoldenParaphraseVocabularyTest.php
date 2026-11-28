<?php

use App\Modules\Listings\Retrieval\GoldenSet;
use App\Modules\Listings\Retrieval\RelevantListings;
use App\Modules\Listings\Seeding\ListingSeeder;
use Illuminate\Support\Facades\DB;

/**
 * "Paraphrase" queries are defined as sharing no vocabulary with the listings their rule calls relevant. This
 * proves it instead of trusting the eye: the query is stemmed with the text search configuration of the
 * search (stop words drop out), and none of its lexemes may occur in the title, make, model or description of
 * any relevant listing. The data is the seeded set the golden set is written for (make seed, seed 1).
 */
it('shares no stemmed word between a paraphrase query and any listing its rule marks relevant', function () {
    app(ListingSeeder::class)->seed(count: 20000, dealers: 200, seed: 1, chunk: 1000);
    $config = config()->string('search.fulltext.config');
    $relevant = app(RelevantListings::class);

    $paraphrases = array_values(array_filter(GoldenSet::load(dirname(__DIR__, 3).'/resources/retrieval/golden-queries.json')->queries, fn ($q) => $q->class === 'paraphrase'));
    expect($paraphrases)->not->toBeEmpty();

    $shared = [];
    foreach ($paraphrases as $query) {
        $ids = $relevant->ids($query);
        expect($ids)->not->toBeEmpty("{$query->id} has no relevant listing");

        $lexemes = DB::scalar('SELECT tsvector_to_array(to_tsvector(?::regconfig, ?))::text', [$config, $query->query]);
        $found = DB::select(
            'SELECT DISTINCT lexeme FROM listings, unnest(tsvector_to_array(search_vector)) AS lexeme WHERE id = ANY(?::bigint[]) AND lexeme = ANY(?::text[]) ORDER BY lexeme',
            ['{'.implode(',', $ids).'}', $lexemes],
        );
        if ($found !== []) {
            $shared[$query->id] = array_map(fn (object $row): string => $row->lexeme, $found);
        }
    }

    expect($shared)->toBe([]);
});
