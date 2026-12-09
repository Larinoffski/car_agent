<?php

use App\Modules\Agent\Tools\InputValidator;
use App\Modules\Agent\Tools\SearchListingsTool;
use App\Shared\Translation\Language;

require_once __DIR__.'/Helpers.php';

// translatedListing() comes from tests/Feature/Listings/TranslatedSearchTest.php.

it('offers an optional language argument limited to the languages of the application', function () {
    $schema = app(SearchListingsTool::class)->inputSchema();
    $validator = new InputValidator;

    expect($schema['properties']['language']['enum'])->toBe(array_column(Language::cases(), 'value'))
        ->and($schema['required'])->toBe(['query'])
        ->and($validator->errors($schema, ['query' => 'suv', 'language' => 'fr']))->toBe([])
        ->and($validator->errors($schema, ['query' => 'suv']))->toBe([])
        ->and($validator->errors($schema, ['query' => 'suv', 'language' => 'de']))->not->toBe([]);
});

it('defaults the language to the one detected in the query and says which it searched', function (string $query, string $language) {
    $listing = translatedListing('Heated seats and a backup camera.');

    $data = decodeToolContent(app(SearchListingsTool::class)->execute(['query' => $query])->content);

    expect($data['language'])->toBe($language)
        ->and(array_column($data['results'], 'id'))->toBe([$listing->id]);
})->with([
    'English' => ['I want a car with heated seats', 'en'],
    'French' => ['je cherche une voiture avec sièges chauffants', 'fr'],
    'Spanish' => ['busco un coche con asientos calefactados', 'es'],
]);

it('lets the model set the language, whatever the query looks like', function () {
    $listing = translatedListing('Heated seats and a backup camera.');

    $explicit = decodeToolContent(app(SearchListingsTool::class)->execute(['query' => 'sièges chauffants', 'language' => 'fr'])->content);
    $wrong = decodeToolContent(app(SearchListingsTool::class)->execute(['query' => 'sièges chauffants', 'language' => 'en'])->content);

    expect($explicit['language'])->toBe('fr')
        ->and(array_column($explicit['results'], 'id'))->toBe([$listing->id])
        // The hybrid search always has a vector list, so the English search of French words still returns the nearest listing; what it cannot do is match the words.
        ->and($wrong['language'])->toBe('en');
});

it('keeps the English search as it was: the same results, now with the language', function () {
    $listing = translatedListing('Heated seats and a backup camera.');

    $result = app(SearchListingsTool::class)->execute(['query' => 'backup camera']);

    expect($result->listingIds)->toBe([$listing->id])
        ->and(decodeToolContent($result->content)['language'])->toBe('en');
});
