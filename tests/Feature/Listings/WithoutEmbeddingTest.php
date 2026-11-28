<?php

use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// runEmbed() comes from EmbedListingsJobTest.php.

/** @return list<string> SELECT statements on listings run by $callback */
function listingSelectsDuring(Closure $callback): array
{
    $selects = [];
    DB::listen(function ($query) use (&$selects) {
        if (preg_match('/^select .* from "listings"/s', $query->sql) && ! str_contains($query->sql, 'FOR UPDATE')) {
            $selects[] = $query->sql;
        }
    });
    $callback();

    return $selects;
}

it('selects every column but the embedding and the search vector', function () {
    $all = Schema::getColumnListing('listings');
    $selected = Listing::query()->withoutEmbedding()->getQuery()->columns;

    expect($selected)->not->toContain('embedding')->not->toContain('search_vector')
        ->and([...$selected, 'embedding', 'search_vector'])->toEqualCanonicalizing($all);
});

it('does not fetch the vector on the list, show and search paths', function (string $uri) {
    $listing = Listing::factory()->create(['description' => 'zephyr quasar']);
    runEmbed([$listing->id]);

    $selects = listingSelectsDuring(fn () => $this->getJson(str_replace('{id}', (string) $listing->id, $uri))->assertOk());

    expect($selects)->not->toBe([]);
    foreach ($selects as $sql) {
        expect($sql)->not->toContain('select *')->not->toContain('"embedding"');
    }
})->with([
    'index' => '/api/v1/listings',
    'show' => '/api/v1/listings/{id}',
    'search' => '/api/v1/listings/search?q=zephyr+quasar',
]);
