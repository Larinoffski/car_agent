<?php

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\SearchMode;
use App\Modules\Listings\Enums\Transmission;
use App\Modules\Listings\Models\Listing;
use App\Shared\Translation\Language;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

// runEmbed() comes from EmbedListingsJobTest.php. The query is a thin layer over ListingSearch, so these tests pin
// the layer (arguments, fields, validation), not the ranking, which the REST tests and the search tests cover.

/**
 * @param  array<string, mixed>  $attributes
 */
function gqlListing(string $words, array $attributes = [], bool $embed = true): Listing
{
    $listing = Listing::factory()->create(['title' => 'Car', 'make' => 'Make', 'model' => 'Model', 'description' => $words, ...$attributes]);
    if ($embed) {
        runEmbed([$listing->id]);
    }

    return $listing;
}

/**
 * @param  array<string, mixed>  $variables
 */
function gql(string $query, array $variables = []): TestResponse
{
    return test()->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

const ALL_FIELDS = 'id score make model year mileageKm priceCents bodyType transmission fuelType title description status createdAt updatedAt dealer { id name city province }';

it('answers in hybrid mode by default and returns only the selected fields', function () {
    $listing = gqlListing('zephyr quasar');

    $response = gql('query ($q: String!) { searchListings(query: $q) { id score } }', ['q' => 'zephyr quasar'])->assertOk();

    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.searchListings'))->toHaveCount(1)
        ->and(array_keys($response->json('data.searchListings.0')))->toBe(['id', 'score'])
        ->and($response->json('data.searchListings.0.id'))->toBe((string) $listing->id)
        // Reciprocal Rank Fusion: the best listing of two lists, 1/61 + 1/61.
        ->and($response->json('data.searchListings.0.score'))->toEqualWithDelta(2 / 61, 1e-9);
});

it('answers each mode with its own score and the nested dealer', function (string $mode) {
    $listing = gqlListing('zephyr quasar');

    $response = gql(
        'query ($q: String!, $mode: SearchMode) { searchListings(query: $q, mode: $mode) { id score dealer { id name city province } } }',
        ['q' => 'zephyr quasar', 'mode' => strtoupper($mode)],
    )->assertOk();

    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.searchListings.0.score'))->toBeFloat()->toBeGreaterThan(0)
        ->and($response->json('data.searchListings.0.dealer'))->toBe([
            'id' => (string) $listing->dealer->id,
            'name' => $listing->dealer->name,
            'city' => $listing->dealer->city,
            'province' => $listing->dealer->province,
        ]);
})->with(['fulltext', 'vector', 'hybrid']);

it('returns what the REST search returns for the same input: ids, order, scores and fields', function (string $mode) {
    foreach (['zephyr quasar nebula', 'zephyr quasar', 'zephyr nebula', 'quasar nebula'] as $words) {
        gqlListing($words);
    }

    $rest = $this->getJson("/api/v1/listings/search?q=zephyr+quasar&mode={$mode}&limit=3")->assertOk()->json('data');
    $graphql = gql(
        'query ($mode: SearchMode) { searchListings(query: "zephyr quasar", mode: $mode, limit: 3) { '.ALL_FIELDS.' } }',
        ['mode' => strtoupper($mode)],
    )->assertOk()->json('data.searchListings');

    expect($graphql)->toHaveCount(count($rest))->not->toBeEmpty();
    foreach ($rest as $i => $row) {
        expect($graphql[$i]['id'])->toBe((string) $row['id'])
            ->and($graphql[$i]['score'])->toBe($row['score'])
            ->and($graphql[$i])->toMatchArray([
                'make' => $row['make'], 'model' => $row['model'], 'year' => $row['year'], 'mileageKm' => $row['mileage_km'],
                'priceCents' => $row['price_cents'], 'title' => $row['title'], 'description' => $row['description'],
                'createdAt' => $row['created_at'], 'updatedAt' => $row['updated_at'],
            ])
            ->and([$graphql[$i]['bodyType'], $graphql[$i]['transmission'], $graphql[$i]['fuelType'], $graphql[$i]['status']])
            ->toBe([strtoupper($row['body_type']), strtoupper($row['transmission']), strtoupper($row['fuel_type']), $row['status']])
            ->and($graphql[$i]['dealer'])->toBe([...$row['dealer'], 'id' => (string) $row['dealer']['id']]);
    }
})->with(['fulltext', 'vector', 'hybrid']);

it('applies each filter', function (string $field, string $filter, string $match, string $other, string $value) {
    $wanted = gqlListing('zephyr quasar', [$field => $match]);
    gqlListing('zephyr quasar', [$field => $other]);

    $response = gql('query ($f: ListingFilter) { searchListings(query: "zephyr quasar", filter: $f) { id } }', ['f' => [$filter => $value]]);

    expect($response->json('errors'))->toBeNull()
        ->and(array_column($response->json('data.searchListings'), 'id'))->toBe([(string) $wanted->id]);
})->with([
    'make' => ['make', 'make', 'Toyota', 'Honda', 'Toyota'],
    'model' => ['model', 'model', 'RAV4', 'Civic', 'RAV4'],
    'body type' => ['body_type', 'bodyType', 'suv', 'sedan', 'SUV'],
    'transmission' => ['transmission', 'transmission', 'manual', 'automatic', 'MANUAL'],
    'fuel type' => ['fuel_type', 'fuelType', 'plug_in_hybrid', 'diesel', 'PLUG_IN_HYBRID'],
]);

it('filters by dealer', function () {
    $wanted = gqlListing('zephyr quasar');
    gqlListing('zephyr quasar');

    $response = gql('query ($d: Int) { searchListings(query: "zephyr quasar", filter: { dealerId: $d }) { id } }', ['d' => $wanted->dealer_id]);

    expect(array_column($response->json('data.searchListings'), 'id'))->toBe([(string) $wanted->id]);
});

it('names the enum values after the cases of the PHP enums, in capitals', function (string $type, string $enum) {
    $response = gql('query ($t: String!) { __type(name: $t) { enumValues { name } } }', ['t' => $type])->assertOk();

    expect(array_column($response->json('data.__type.enumValues'), 'name'))
        ->toEqualCanonicalizing(array_map(fn (BackedEnum $case): string => strtoupper((string) $case->value), $enum::cases()));
})->with([
    ['SearchMode', SearchMode::class],
    ['BodyType', BodyType::class],
    ['Transmission', Transmission::class],
    ['FuelType', FuelType::class],
]);

it('accepts every value of every enum', function (string $argument) {
    $response = gql("{ searchListings(query: \"car\", {$argument}) { id } }")->assertOk();

    expect($response->json('errors'))->toBeNull()->and($response->json('data.searchListings'))->toBeArray();
})->with(function () {
    foreach (SearchMode::cases() as $case) {
        yield "mode {$case->value}" => ['mode: '.strtoupper($case->value)];
    }
    foreach ([['bodyType', BodyType::class], ['transmission', Transmission::class], ['fuelType', FuelType::class]] as [$field, $enum]) {
        foreach ($enum::cases() as $case) {
            yield "{$field} {$case->value}" => ["filter: { {$field}: ".strtoupper($case->value).' }'];
        }
    }
});

it('rejects invalid input as a validation error, not a 500', function (string $query, array $variables, string $field) {
    $response = gql($query, $variables)->assertOk();

    expect($response->json('data.searchListings'))->toBeNull()
        ->and($response->json('errors.0.extensions.validation'))->toHaveKey($field)
        ->and($response->json('errors.0.extensions.debugMessage'))->toBeNull();
})->with([
    'limit too large' => ['query { searchListings(query: "car", limit: 500) { id } }', [], 'limit'],
    'limit zero' => ['query { searchListings(query: "car", limit: 0) { id } }', [], 'limit'],
    'blank query' => ['query { searchListings(query: "   ") { id } }', [], 'query'],
    'empty query' => ['query { searchListings(query: "") { id } }', [], 'query'],
    'query of 201 characters' => ['query ($q: String!) { searchListings(query: $q) { id } }', ['q' => str_repeat('a', 201)], 'query'],
    'NUL in query' => ['query ($q: String!) { searchListings(query: $q) { id } }', ['q' => "su\0v"], 'query'],
    'NUL in make' => ['query ($q: String!) { searchListings(query: "car", filter: { make: $q }) { id } }', ['q' => "To\0yota"], 'filter.make'],
    'NUL in model' => ['query ($q: String!) { searchListings(query: "car", filter: { model: $q }) { id } }', ['q' => "RA\0V4"], 'filter.model'],
    'make of 65 characters' => ['query ($q: String!) { searchListings(query: "car", filter: { make: $q }) { id } }', ['q' => str_repeat('a', 65)], 'filter.make'],
    'dealer id zero' => ['query { searchListings(query: "car", filter: { dealerId: 0 }) { id } }', [], 'filter.dealerId'],
]);

it('searches with the default limit of 10 when none is given', function () {
    foreach (range(1, 12) as $i) {
        gqlListing("zephyr number{$i}", embed: false);
    }

    $response = gql('{ searchListings(query: "zephyr", mode: FULLTEXT) { id } }')->assertOk();

    expect($response->json('data.searchListings'))->toHaveCount(10);
});

it('does not fail on a NUL at the edge of a variable: the framework trims it before the query sees it', function () {
    $response = gql('query ($q: String!) { searchListings(query: $q) { id } }', ['q' => "suv\0"])->assertOk();

    expect($response->json('errors'))->toBeNull()->and($response->json('data.searchListings'))->toBeArray();
});

it('accepts a query of exactly 200 characters and a limit of exactly 50', function () {
    $response = gql('query ($q: String!) { searchListings(query: $q, limit: 50) { id } }', ['q' => str_repeat('a', 200)])->assertOk();

    expect($response->json('errors'))->toBeNull()->and($response->json('data.searchListings'))->toBeArray();
});

it('rejects an unknown enum value and a missing query as GraphQL validation errors', function (string $query) {
    $response = gql($query)->assertOk();

    expect($response->json('errors.0.message'))->not->toBeEmpty()
        ->and($response->json('data'))->toBeNull();
})->with([
    'unknown mode' => ['{ searchListings(query: "car", mode: FUZZY) { id } }'],
    'unknown body type' => ['{ searchListings(query: "car", filter: { bodyType: SPACESHIP }) { id } }'],
    'missing query' => ['{ searchListings { id } }'],
    'NUL in a string of the document' => ['{ searchListings(query: "su\u0000v") { id } }'],
    'unknown field' => ['{ searchListings(query: "car") { embedding } }'],
]);

it('loads the dealers of all hits without one query per hit and never selects the embedding or the search vector', function () {
    $created = 0;
    $statements = function (int $more) use (&$created): array {
        foreach (range(1, $more) as $_) {
            gqlListing('zephyr number'.++$created);
        }
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $response = gql('{ searchListings(query: "zephyr", mode: FULLTEXT, limit: 50) { id dealer { id name } } }')->assertOk();
        expect($response->json('data.searchListings'))->toHaveCount($created);

        return $queries;
    };

    $few = $statements(2);
    $many = $statements(10);

    expect(count($many))->toBe(count($few));
    $loads = array_filter($many, fn (string $sql): bool => str_contains($sql, 'from "listings" where "id" in'));
    expect($loads)->toHaveCount(1);
    foreach ($loads as $sql) {
        expect($sql)->not->toContain('"embedding"')->not->toContain('"search_vector"')->not->toContain('*');
    }
});

// translatedListing() comes from TranslatedSearchTest.php.

it('searches English and reports the language when lang is not given', function () {
    $listing = translatedListing('Heated seats and a backup camera.');

    $response = gql('{ searchListings(query: "backup camera") { id language translation { title } } }')->assertOk();

    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.searchListings'))->toBe([['id' => (string) $listing->id, 'language' => 'EN', 'translation' => null]]);
});

it('searches the translations with lang and returns the translated text next to the original', function (string $lang, string $query, string $description) {
    $listing = translatedListing('Heated seats and a backup camera.');

    $response = gql('query ($q: String!, $lang: Language) { searchListings(query: $q, lang: $lang) { id language description translation { language title description } } }', ['q' => $query, 'lang' => $lang])->assertOk();

    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.searchListings.0.id'))->toBe((string) $listing->id)
        ->and($response->json('data.searchListings.0.language'))->toBe($lang)
        ->and($response->json('data.searchListings.0.description'))->toBe('Heated seats and a backup camera.')
        ->and($response->json('data.searchListings.0.translation'))->toBe(['language' => $lang, 'title' => '2019 Toyota Camry '.($lang === 'FR' ? 'Sport' : 'Deportivo'), 'description' => $description]);
})->with([
    'French' => ['FR', 'caméra de recul', 'Sièges chauffants et une caméra de recul.'],
    'Spanish' => ['ES', 'cámara de reversa', 'Asientos calefactados y una cámara de reversa.'],
]);

it('returns what the REST search returns for a translated search', function () {
    translatedListing('Heated seats and a backup camera.');
    translatedListing('Heated seats.');

    $rest = $this->getJson('/api/v1/listings/search?'.http_build_query(['q' => 'sièges chauffants', 'lang' => 'fr']))->assertOk()->json('data');
    $graphql = gql('{ searchListings(query: "sièges chauffants", lang: FR) { id score translation { title description } } }')->assertOk()->json('data.searchListings');

    expect($graphql)->toHaveCount(count($rest))->not->toBeEmpty();
    foreach ($rest as $i => $row) {
        expect($graphql[$i]['id'])->toBe((string) $row['id'])
            ->and($graphql[$i]['score'])->toBe($row['score'])
            ->and($graphql[$i]['translation'])->toBe(['title' => $row['translation']['title'], 'description' => $row['translation']['description']]);
    }
});

it('rejects a language that the schema does not know', function () {
    $response = gql('{ searchListings(query: "camry", lang: DE) { id } }')->assertOk();

    expect($response->json('errors.0.message'))->toContain('DE');
});

it('names the values of Language after the languages of the application', function () {
    $response = gql('{ __type(name: "Language") { enumValues { name } } }')->assertOk();

    expect(array_column($response->json('data.__type.enumValues'), 'name'))
        ->toEqualCanonicalizing(array_map(fn (Language $case): string => strtoupper($case->value), Language::cases()));
});
