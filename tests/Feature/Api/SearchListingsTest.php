<?php

use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;
use Spectator\Spectator;

// runEmbed() comes from EmbedListingsJobTest.php. These tests pin mode=vector; the other modes are in SearchModesTest.php.

/**
 * @param  array<string, mixed>  $attributes
 */
function searchable(string $words, array $attributes = []): Listing
{
    $listing = Listing::factory()->create(['title' => 'Car', 'description' => $words, ...$attributes]);
    runEmbed([$listing->id]);

    return $listing;
}

/** @return list<int> */
function searchIds(string $uri): array
{
    return array_column(test()->getJson($uri)->assertOk()->assertValidResponse(200)->json('data'), 'id');
}

it('returns the closest listings first, each with its dealer and a score', function () {
    searchable('alpha bravo charlie');
    $best = searchable('zephyr quasar nebula');
    searchable('delta echo foxtrot');

    $response = $this->getJson('/api/v1/listings/search?mode=vector&q=zephyr+quasar')
        ->assertOk()
        ->assertValidResponse(200);

    expect($response->json('data.0.id'))->toBe($best->id)
        ->and($response->json('data.0.dealer.id'))->toBe($best->dealer_id)
        ->and($response->json('data.0.score'))->toBeFloat()->toBeGreaterThan($response->json('data.1.score'))
        ->and($response->json('data'))->toHaveCount(3);
});

it('returns active listings only', function () {
    $active = searchable('zephyr quasar');
    searchable('zephyr quasar nebula', ['status' => 'sold']);

    expect(searchIds('/api/v1/listings/search?mode=vector&q=zephyr+quasar+nebula'))->toBe([$active->id]);
});

it('applies each filter', function (string $filter, mixed $match, mixed $other, string $value) {
    $wanted = searchable('zephyr quasar', [$filter => $match]);
    searchable('zephyr quasar', [$filter => $other]);

    expect(searchIds("/api/v1/listings/search?mode=vector&q=zephyr+quasar&{$filter}={$value}"))->toBe([$wanted->id]);
})->with([
    'make' => ['make', 'Toyota', 'Honda', 'Toyota'],
    'model' => ['model', 'RAV4', 'Civic', 'RAV4'],
    'body_type' => ['body_type', 'suv', 'sedan', 'suv'],
    'transmission' => ['transmission', 'manual', 'automatic', 'manual'],
    'fuel_type' => ['fuel_type', 'plug_in_hybrid', 'diesel', 'plug_in_hybrid'],
]);

it('filters by dealer', function () {
    [$one, $two] = [Dealer::factory()->create(), Dealer::factory()->create()];
    $wanted = searchable('zephyr quasar', ['dealer_id' => $one->id]);
    searchable('zephyr quasar', ['dealer_id' => $two->id]);

    expect(searchIds("/api/v1/listings/search?mode=vector&q=zephyr+quasar&dealer_id={$one->id}"))->toBe([$wanted->id]);
});

it('returns ten listings by default and honours limit', function () {
    foreach (range(1, 12) as $i) {
        searchable("zephyr quasar number{$i}");
    }

    expect(searchIds('/api/v1/listings/search?mode=vector&q=zephyr+quasar'))->toHaveCount(10)
        ->and(searchIds('/api/v1/listings/search?mode=vector&q=zephyr+quasar&limit=3'))->toHaveCount(3)
        ->and(searchIds('/api/v1/listings/search?mode=vector&q=zephyr+quasar&limit=50'))->toHaveCount(12);
});

it('answers a query without word tokens with an empty list', function () {
    searchable('zephyr quasar');

    $this->getJson('/api/v1/listings/search?mode=vector&q=!!!')
        ->assertOk()
        ->assertValidResponse(200)
        ->assertExactJson(['data' => [], 'meta' => ['mode' => 'vector', 'lang' => 'en']]);
});

it('runs the same number of queries whatever the number of hits', function () {
    $count = function (int $listings): int {
        Listing::query()->delete();
        foreach (range(1, $listings) as $i) {
            searchable("zephyr quasar number{$i}");
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/listings/search?mode=vector&q=zephyr+quasar&limit=50')->assertOk();

        return count(DB::getQueryLog());
    };

    expect($count(3))->toBe($count(12));
});

it('rejects a missing or blank q with 422', function (string $query) {
    $this->getJson("/api/v1/listings/search{$query}")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors('q');
})->with([
    'missing' => [''],
    'empty' => ['?q='],
    'blank' => ['?q=+++'],
]);

it('accepts a q of exactly 200 characters', function () {
    $this->getJson('/api/v1/listings/search?q='.str_repeat('a', 200))->assertOk()->assertValidResponse(200);
});

it('rejects a q that is 201 characters long', function () {
    $this->getJson('/api/v1/listings/search?q='.str_repeat('a', 201))->assertUnprocessable()->assertJsonValidationErrors('q');
});

it('rejects a NUL byte in q, make and model with 422', function (string $field, string $value) {
    $query = $field === 'q' ? "q={$value}" : "q=car&{$field}={$value}";

    $this->getJson("/api/v1/listings/search?{$query}")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors($field);
})->with([
    'q NUL' => ['q', '%00'],
    'q NUL inside' => ['q', 'su%00v'],
    'q NUL at the end' => ['q', 'suv%00'],
    'make NUL' => ['make', 'To%00yota'],
    'model NUL' => ['model', '%00'],
]);

it('rejects invalid UTF-8 in q, make and model with 422', function (string $field, string $value) {
    // Spectator cannot JSON-encode these bytes when it checks the request, so it is switched off here.
    Spectator::reset();
    $query = $field === 'q' ? "q={$value}" : "q=car&{$field}={$value}";

    $this->getJson("/api/v1/listings/search?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'q bytes' => ['q', '%FF'],
    'q truncated sequence' => ['q', 'su%E3%81'],
    'make bytes' => ['make', '%FF'],
    'model bytes' => ['model', '%C3%28'],
]);

it('rejects a limit outside 1..50 and a malformed filter with 422', function (string $query, string $field) {
    $this->getJson("/api/v1/listings/search?q=car&{$query}")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors($field);
})->with([
    'limit zero' => ['limit=0', 'limit'],
    'limit 51' => ['limit=51', 'limit'],
    'limit text' => ['limit=many', 'limit'],
    'body_type' => ['body_type=spaceship', 'body_type'],
    'transmission' => ['transmission=cvt', 'transmission'],
    'fuel_type' => ['fuel_type=steam', 'fuel_type'],
    'dealer_id zero' => ['dealer_id=0', 'dealer_id'],
    'dealer_id text' => ['dealer_id=abc', 'dealer_id'],
    'make too long' => ['make='.str_repeat('m', 65), 'make'],
]);

it('is not mistaken for a listing id', function () {
    $this->getJson('/api/v1/listings/search?q=car')->assertOk();
    $this->getJson('/api/v1/listings/searching')->assertNotFound()->assertValidResponse(404);
});

it('answers 429 as JSON once an address has used up the search rate limit', function () {
    config(['vector.search.rate_limit_per_minute' => 3]);

    foreach (range(1, 3) as $_) {
        $this->getJson('/api/v1/listings/search?q=car')->assertOk();
    }

    $this->getJson('/api/v1/listings/search?q=car')
        ->assertStatus(429)
        ->assertValidResponse(429)
        ->assertHeader('Retry-After')
        ->assertJsonStructure(['message']);
});

it('counts the search limit per client address', function () {
    config(['vector.search.rate_limit_per_minute' => 1]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->getJson('/api/v1/listings/search?q=car')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->getJson('/api/v1/listings/search?q=car')->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.2'])->getJson('/api/v1/listings/search?q=car')->assertOk();
});

it('does not limit the other listing endpoints', function () {
    config(['vector.search.rate_limit_per_minute' => 1]);

    foreach (range(1, 3) as $_) {
        $this->getJson('/api/v1/listings')->assertOk();
    }
});
