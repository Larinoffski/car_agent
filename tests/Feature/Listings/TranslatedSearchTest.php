<?php

use App\Modules\Listings\Enums\SearchMode;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Models\ListingTranslation;
use App\Modules\Listings\Search\ListingSearch;
use App\Modules\Listings\Search\ListingSearchHit;
use App\Shared\Translation\Language;
use Illuminate\Support\Facades\DB;

// runEmbed() comes from EmbedListingsJobTest.php, runTranslate() from TranslateListingsJobTest.php.

/**
 * A listing whose text is English, embedded and translated with the default (glossary) translator.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<Language>  $languages
 */
function translatedListing(string $description, array $attributes = [], array $languages = [Language::Fr, Language::Es]): Listing
{
    $listing = Listing::factory()->create(['title' => '2019 Toyota Camry Sport', 'make' => 'Toyota', 'model' => 'Camry', 'description' => $description, ...$attributes]);
    runEmbed([$listing->id]);
    foreach ($languages as $language) {
        runTranslate([$listing->id], $language);
    }

    return $listing;
}

/**
 * @param  array<string, string|int>  $filters
 * @return list<int>
 */
function searchIdsIn(Language $language, SearchMode $mode, string $query, array $filters = []): array
{
    return array_map(
        fn (ListingSearchHit $hit): int => $hit->listing->id,
        app(ListingSearch::class)->search($mode, $query, 10, $filters, $language),
    );
}

it('finds in French, in every mode, a listing whose original text is English', function (SearchMode $mode) {
    $listing = translatedListing('Heated seats and a backup camera.');
    translatedListing('Leather seats and remote start.');

    // The French words of the translation; the English ones are nowhere in the French index.
    expect(searchIdsIn(Language::Fr, $mode, 'caméra de recul'))->toContain($listing->id);
})->with([SearchMode::Fulltext, SearchMode::Vector, SearchMode::Hybrid]);

it('finds in Spanish, in every mode, a listing whose original text is English', function (SearchMode $mode) {
    $listing = translatedListing('Heated seats and a backup camera.');
    translatedListing('Leather seats and remote start.');

    expect(searchIdsIn(Language::Es, $mode, 'cámara de reversa'))->toContain($listing->id);
})->with([SearchMode::Fulltext, SearchMode::Vector, SearchMode::Hybrid]);

it('ranks the listing that has the words first', function (SearchMode $mode) {
    translatedListing('Leather seats and remote start.');
    $listing = translatedListing('Heated seats and a backup camera.');

    expect(searchIdsIn(Language::Fr, $mode, 'caméra de recul')[0])->toBe($listing->id);
})->with([SearchMode::Fulltext, SearchMode::Vector, SearchMode::Hybrid]);

it('matches French stems, not only the words as written', function () {
    $listing = translatedListing('Heated seats.');

    // The translation says "sièges chauffants"; the query is the singular.
    expect(searchIdsIn(Language::Fr, SearchMode::Fulltext, 'siège chauffant'))->toBe([$listing->id]);
});

it('does not find the English words in a French search, nor the French words in the English one', function () {
    translatedListing('Heated seats and a backup camera.');

    expect(searchIdsIn(Language::Fr, SearchMode::Fulltext, 'backup camera'))->toBe([])
        ->and(searchIdsIn(Language::En, SearchMode::Fulltext, 'caméra de recul'))->toBe([]);
});

it('searches the translations of the language of the query only', function () {
    $listing = translatedListing('Heated seats.', languages: [Language::Fr]);
    $other = translatedListing('Heated seats.', languages: [Language::Es]);

    expect(searchIdsIn(Language::Fr, SearchMode::Fulltext, 'sièges chauffants'))->toBe([$listing->id])
        ->and(searchIdsIn(Language::Es, SearchMode::Fulltext, 'asientos calefactados'))->toBe([$other->id]);
});

it('returns the translation next to the original listing', function () {
    $listing = translatedListing('Heated seats and a backup camera.');

    $hit = app(ListingSearch::class)->search(SearchMode::Hybrid, 'caméra de recul', 5, [], Language::Fr)[0];

    expect($hit->listing->id)->toBe($listing->id)
        ->and($hit->listing->description)->toBe('Heated seats and a backup camera.')
        ->and($hit->translation)->toBeInstanceOf(ListingTranslation::class)
        ->and($hit->translation?->language)->toBe('fr')
        ->and($hit->translation?->description)->toBe('Sièges chauffants et une caméra de recul.')
        ->and($hit->score)->toBeGreaterThan(0);
});

it('applies the filters and returns active listings only', function (SearchMode $mode) {
    $toyota = translatedListing('Heated seats.', ['make' => 'Toyota']);
    translatedListing('Heated seats.', ['make' => 'Honda']);
    translatedListing('Heated seats.', ['make' => 'Toyota', 'status' => 'sold']);

    expect(searchIdsIn(Language::Fr, $mode, 'sièges chauffants', ['make' => 'Toyota']))->toBe([$toyota->id]);
})->with([SearchMode::Fulltext, SearchMode::Vector, SearchMode::Hybrid]);

it('does not return a listing that has no translation in the language', function (SearchMode $mode) {
    $translated = translatedListing('Heated seats.', languages: [Language::Fr]);
    translatedListing('Heated seats.', languages: []);

    expect(searchIdsIn(Language::Fr, $mode, 'sièges chauffants'))->toBe([$translated->id])
        ->and(searchIdsIn(Language::Es, $mode, 'asientos calefactados'))->toBe([]);
})->with([SearchMode::Fulltext, SearchMode::Vector, SearchMode::Hybrid]);

it('searches the listings table as before in English, and its hits have no translation', function () {
    $listing = translatedListing('Heated seats and a backup camera.');

    $default = app(ListingSearch::class)->search(SearchMode::Hybrid, 'backup camera', 5);
    $english = app(ListingSearch::class)->search(SearchMode::Hybrid, 'backup camera', 5, [], Language::En);

    expect(array_map(fn ($hit) => [$hit->listing->id, $hit->score], $default))->toBe(array_map(fn ($hit) => [$hit->listing->id, $hit->score], $english))
        ->and($default[0]->listing->id)->toBe($listing->id)
        ->and($default[0]->translation)->toBeNull();
});

it('loads the hits of a translated search with a fixed number of queries and without vector columns', function () {
    foreach (range(1, 6) as $i) {
        translatedListing('Heated seats.');
    }
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $hits = app(ListingSearch::class)->search(SearchMode::Fulltext, 'sièges chauffants', 10, [], Language::Fr);

    $reads = array_filter($queries, fn (string $sql): bool => str_starts_with(ltrim($sql), 'select') && str_contains($sql, 'from "'));
    expect($hits)->toHaveCount(6)
        // The ranking query, the translations, the listings and the dealers.
        ->and(count($reads))->toBeLessThanOrEqual(4)
        // `select *` is fine for dealers; on listings and translations it would carry the vector and the tsvector.
        ->and(array_filter($queries, fn (string $sql): bool => preg_match('/select \* from "listing(_translation)?s"/', $sql) === 1))->toBe([]);
});
