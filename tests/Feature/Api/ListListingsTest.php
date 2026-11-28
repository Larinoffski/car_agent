<?php

use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spectator\Spectator;

/**
 * Ids of every listing on every page, following links.next from the first request.
 *
 * @return array{ids: list<int>, pages: int}
 */
function walk(string $uri): array
{
    $ids = [];
    $pages = 0;

    do {
        $response = test()->getJson($uri)->assertOk()->assertValidResponse(200);
        $ids = [...$ids, ...array_column($response->json('data'), 'id')];
        $uri = $response->json('links.next');
        $pages++;
    } while ($uri !== null && $pages < 50);

    return ['ids' => $ids, 'pages' => $pages];
}

/** @return list<string> */
function titles(string $uri): array
{
    $response = test()->getJson($uri)->assertOk()->assertValidResponse(200);

    return array_column($response->json('data'), 'title');
}

/** @return array{ottawa: int, calgary: int} the dealer ids */
function fleet(): array
{
    $ottawa = Dealer::factory()->create();
    $calgary = Dealer::factory()->create();

    $rows = [
        // title, dealer, make, model, year, mileage, price, body, transmission, fuel
        ['A', $ottawa, 'Toyota', 'RAV4', 2020, 54000, 2900000, 'suv', 'automatic', 'hybrid'],
        ['B', $ottawa, 'Toyota', 'Corolla', 2015, 120000, 1100000, 'sedan', 'manual', 'gasoline'],
        ['C', $calgary, 'Honda', 'Civic', 2018, 80000, 1800000, 'sedan', 'manual', 'gasoline'],
        ['D', $calgary, 'Ford', 'F-150', 2022, 15000, 6500000, 'pickup', 'automatic', 'diesel'],
        ['E', $calgary, 'Tesla', 'Model 3', 2023, 9000, 5200000, 'sedan', 'automatic', 'electric'],
        ['F', $ottawa, 'Toyota', 'RAV4', 2012, 190000, 900000, 'suv', 'automatic', 'gasoline'],
    ];

    foreach ($rows as $i => [$title, $dealer, $make, $model, $year, $km, $price, $body, $transmission, $fuel]) {
        Listing::factory()->for($dealer)->create([
            'title' => $title, 'make' => $make, 'model' => $model, 'year' => $year, 'mileage_km' => $km,
            'price_cents' => $price, 'body_type' => $body, 'transmission' => $transmission, 'fuel_type' => $fuel,
            'created_at' => now()->subDays(10 - $i),
        ]);
    }

    return ['ottawa' => $ottawa->id, 'calgary' => $calgary->id];
}

it('lists active listings only, each with its dealer embedded', function () {
    $dealer = Dealer::factory()->create(['name' => 'Maple Auto', 'city' => 'Ottawa', 'province' => 'ON']);
    $active = Listing::factory()->for($dealer)->create();
    Listing::factory()->for($dealer)->sold()->create();

    $this->getJson('/api/v1/listings')
        ->assertOk()
        ->assertValidResponse(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $active->id)
        ->assertJsonPath('data.0.dealer', ['id' => $dealer->id, 'name' => 'Maple Auto', 'city' => 'Ottawa', 'province' => 'ON'])
        ->assertJsonPath('meta.per_page', 20)
        ->assertJsonPath('meta.next_cursor', null);
});

it('returns an empty page when nothing matches', function () {
    $this->getJson('/api/v1/listings?make=Nothing')
        ->assertOk()
        ->assertValidResponse(200)
        ->assertJsonCount(0, 'data');
});

it('filters by one parameter', function (string $query, array $expected) {
    $dealers = fleet();

    $found = titles('/api/v1/listings?'.str_replace(['{ottawa}', '{calgary}'], [$dealers['ottawa'], $dealers['calgary']], $query));
    sort($found);

    expect($found)->toBe($expected);
})->with([
    'make' => ['make=Toyota', ['A', 'B', 'F']],
    'make is exact' => ['make=toyota', []],
    'model' => ['model=RAV4', ['A', 'F']],
    'year_min' => ['year_min=2020', ['A', 'D', 'E']],
    'year_max' => ['year_max=2015', ['B', 'F']],
    'price_min' => ['price_min=5200000', ['D', 'E']],
    'price_max' => ['price_max=1100000', ['B', 'F']],
    'mileage_max' => ['mileage_max=80000', ['A', 'C', 'D', 'E']],
    'body_type' => ['body_type=sedan', ['B', 'C', 'E']],
    'transmission' => ['transmission=manual', ['B', 'C']],
    'fuel_type' => ['fuel_type=electric', ['E']],
    'dealer_id' => ['dealer_id={calgary}', ['C', 'D', 'E']],
]);

it('combines filters with AND', function () {
    $dealers = fleet();

    expect(titles("/api/v1/listings?make=Toyota&model=RAV4&year_min=2015&fuel_type=hybrid&dealer_id={$dealers['ottawa']}&price_max=3000000&mileage_max=60000&body_type=suv&transmission=automatic"))
        ->toBe(['A'])
        ->and(titles('/api/v1/listings?make=Toyota&year_min=2016'))->toBe(['A'])
        ->and(titles("/api/v1/listings?make=Honda&dealer_id={$dealers['ottawa']}"))->toBe([]);
});

it('never lists a sold listing even when it matches every filter', function () {
    fleet();
    Listing::factory()->sold()->create(['make' => 'Toyota', 'model' => 'RAV4', 'title' => 'SOLD']);

    expect(titles('/api/v1/listings?make=Toyota'))->not->toContain('SOLD');
});

it('sorts by newest by default and by price in both directions', function () {
    fleet();

    expect(titles('/api/v1/listings'))->toBe(['F', 'E', 'D', 'C', 'B', 'A'])
        ->and(titles('/api/v1/listings?sort=newest'))->toBe(['F', 'E', 'D', 'C', 'B', 'A'])
        ->and(titles('/api/v1/listings?sort=price_asc'))->toBe(['F', 'B', 'C', 'A', 'E', 'D'])
        ->and(titles('/api/v1/listings?sort=price_desc'))->toBe(['D', 'E', 'A', 'C', 'B', 'F']);
});

it('pages through all listings without duplicates or gaps', function (string $sort) {
    Listing::factory()->count(23)->create();

    $walked = walk("/api/v1/listings?per_page=5&sort=$sort");

    expect($walked['pages'])->toBe(5)
        ->and($walked['ids'])->toHaveCount(23)
        ->and(array_unique($walked['ids']))->toHaveCount(23)
        ->and($walked['ids'])->toEqualCanonicalizing(Listing::query()->pluck('id')->all());
})->with(['newest', 'price_asc', 'price_desc']);

it('keeps pages stable when many listings tie on the sort key', function (string $sort, string $direction) {
    $at = now()->subDay();
    Listing::factory()->count(25)->create(['created_at' => $at, 'price_cents' => 1500000]);

    $walked = walk("/api/v1/listings?per_page=4&sort=$sort");

    $expected = Listing::query()->orderBy('id', $direction)->pluck('id')->all();

    expect($walked['ids'])->toBe($expected);
})->with([
    'newest' => ['newest', 'desc'],
    'price_asc' => ['price_asc', 'asc'],
    'price_desc' => ['price_desc', 'desc'],
]);

it('keeps the filters and the sort on the next page link', function () {
    Listing::factory()->count(6)->create(['make' => 'Mazda']);
    Listing::factory()->count(6)->create(['make' => 'Subaru']);

    $first = $this->getJson('/api/v1/listings?make=Mazda&per_page=4&sort=price_asc')->assertOk();
    $next = $first->json('links.next');

    expect($next)->toContain('make=Mazda')->toContain('sort=price_asc')->toContain('per_page=4');

    $second = $this->getJson($next)->assertOk()->assertValidResponse(200);

    expect($second->json('data'))->toHaveCount(2)
        ->and(array_unique(array_column(array_column($second->json('data'), 'make'), null)))->toBe([0 => 'Mazda']);
});

it('defaults to 20 per page and accepts 1 to 100', function () {
    Listing::factory()->count(101)->create();

    $this->getJson('/api/v1/listings')->assertOk()->assertJsonCount(20, 'data');
    $this->getJson('/api/v1/listings?per_page=1')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/listings?per_page=100')->assertOk()->assertValidResponse(200)->assertJsonCount(100, 'data');
});

it('rejects invalid parameters with 422 and field errors', function (string $query, string $field) {
    $this->getJson("/api/v1/listings?$query")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors($field);
})->with([
    'per_page zero' => ['per_page=0', 'per_page'],
    'per_page too large' => ['per_page=101', 'per_page'],
    'per_page text' => ['per_page=many', 'per_page'],
    'unknown body type' => ['body_type=spaceship', 'body_type'],
    'unknown transmission' => ['transmission=cvt', 'transmission'],
    'unknown fuel type' => ['fuel_type=steam', 'fuel_type'],
    'unknown sort' => ['sort=cheapest', 'sort'],
    'year not a number' => ['year_min=old', 'year_min'],
    'year out of range' => ['year_max=3000', 'year_max'],
    'negative price' => ['price_min=-5', 'price_min'],
    'price as float' => ['price_max=1.5', 'price_max'],
    'negative mileage' => ['mileage_max=-1', 'mileage_max'],
    'dealer zero' => ['dealer_id=0', 'dealer_id'],
    'year_min above year_max' => ['year_min=2020&year_max=2010', 'year_max'],
    'price_min above price_max' => ['price_min=2000&price_max=1000', 'price_max'],
    'garbage cursor' => ['cursor=not-a-cursor', 'cursor'],
    'array instead of string' => ['make[]=a', 'make'],
]);

it('accepts equal minimum and maximum', function () {
    Listing::factory()->create(['year' => 2019, 'price_cents' => 100000]);

    $this->getJson('/api/v1/listings?year_min=2019&year_max=2019&price_min=100000&price_max=100000')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('answers errors on /api as JSON whatever the Accept header says', function () {
    $this->get('/api/v1/listings?per_page=0', ['Accept' => 'text/html'])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message', 'errors' => ['per_page']]);

    $this->get('/api/v1/nothing-here', ['Accept' => 'text/html'])
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);

    $this->post('/api/v1/listings', [], ['Accept' => 'text/html'])
        ->assertStatus(405)
        ->assertHeader('Content-Type', 'application/json');
});

it('answers an unexpected failure as JSON', function () {
    Route::middleware('api')->get('/api/v1/boom', fn () => throw new RuntimeException('boom'));

    $this->get('/api/v1/boom', ['Accept' => 'text/html'])
        ->assertStatus(500)
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);
});

it('runs the same number of queries whatever the page size', function () {
    Listing::factory()->count(60)->create();

    $count = function (int $perPage): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->getJson("/api/v1/listings?per_page=$perPage")->assertOk()->assertJsonCount($perPage, 'data');

        return count(DB::getQueryLog());
    };

    $few = $count(2);
    $many = $count(50);

    expect($many)->toBe($few)->and($many)->toBeLessThanOrEqual(2);
});

function cursorOf(array $parameters): string
{
    return rtrim(strtr(base64_encode((string) json_encode($parameters)), '+/', '-_'), '=');
}

it('rejects a cursor taken from another sort with 422', function (string $from, string $to) {
    Listing::factory()->count(6)->create();

    $cursor = test()->getJson("/api/v1/listings?per_page=2&sort=$from")->json('meta.next_cursor');

    test()->getJson("/api/v1/listings?per_page=2&sort=$to&cursor=$cursor")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors('cursor');
})->with([
    'price to newest' => ['price_asc', 'newest'],
    'newest to price' => ['newest', 'price_asc'],
]);

it('rejects a forged cursor with 422', function (string $sort, array $parameters) {
    $this->getJson("/api/v1/listings?sort=$sort&cursor=".cursorOf($parameters))
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors('cursor');
})->with([
    'newest, date is text' => ['newest', ['created_at' => 'x', 'id' => 1, '_pointsToNextItems' => true]],
    'newest, date has a time zone' => ['newest', ['created_at' => '2026-10-31T21:21:25Z', 'id' => 1, '_pointsToNextItems' => true]],
    'newest, id is text' => ['newest', ['created_at' => '2026-10-31 21:21:25', 'id' => 'abc', '_pointsToNextItems' => true]],
    'newest, id is an array' => ['newest', ['created_at' => '2026-10-31 21:21:25', 'id' => [1], '_pointsToNextItems' => true]],
    'newest, id missing' => ['newest', ['created_at' => '2026-10-31 21:21:25', '_pointsToNextItems' => true]],
    'newest, direction missing' => ['newest', ['created_at' => '2026-10-31 21:21:25', 'id' => 1]],
    'price, price is text' => ['price_asc', ['price_cents' => 'abc', 'id' => 1, '_pointsToNextItems' => true]],
    'price, price is negative' => ['price_desc', ['price_cents' => -1, 'id' => 1, '_pointsToNextItems' => true]],
    'price, id is huge text' => ['price_asc', ['price_cents' => 5, 'id' => '99999999999999999999', '_pointsToNextItems' => true]],
    'price, id is a float' => ['price_asc', ['price_cents' => 5, 'id' => 1.5, '_pointsToNextItems' => true]],
    'not an object' => ['newest', [1, 2, 3]],
]);

it('rejects a cursor longer than 2048 characters with 422', function () {
    $this->getJson('/api/v1/listings?cursor='.str_repeat('a', 2049))
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors('cursor');
});

it('rejects a NUL byte in make and model with 422', function (string $field, string $value) {
    $this->getJson("/api/v1/listings?$field=$value")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors($field);
})->with([
    'make NUL' => ['make', '%00'],
    'make NUL inside' => ['make', 'To%00yota'],
    'make NUL at the end' => ['make', 'Toyota%00'],
    'model NUL' => ['model', '%00'],
]);

it('rejects invalid UTF-8 in make and model with 422', function (string $field, string $value) {
    // Spectator cannot JSON-encode these bytes when it checks the request, so it is switched off here.
    Spectator::reset();

    $this->getJson("/api/v1/listings?$field=$value")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'make bytes' => ['make', '%FF'],
    'make truncated sequence' => ['make', 'Toy%E3%81'],
    'model bytes' => ['model', '%C3%28'],
]);

it('keeps unexpected failures free of internals when debug is off', function () {
    config(['app.debug' => false]);
    Route::middleware('api')->get('/api/v1/boom', fn () => throw new RuntimeException('secret detail'));

    $this->get('/api/v1/boom', ['Accept' => 'text/html'])
        ->assertStatus(500)
        ->assertExactJson(['message' => 'Server Error']);
});

it('keeps a 404 free of a trace when debug is off', function () {
    config(['app.debug' => false]);

    $this->getJson('/api/v1/listings/999999')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Listing not found.']);
});
