<?php

use App\Shared\VectorStore\VectorStore;
use GraphQL\Validator\Rules\DisableIntrospection;
use Illuminate\Support\Facades\Route;

// gql() comes from SearchListingsQueryTest.php. The endpoint is public (ADR 0037), so its limits are tested here.

// Hybrid search throws a RuntimeException that names the store and an ADR when the vector store is not pgvector (ADR 0045).
function breakHybridSearch(): void
{
    config(['vector.store' => 'qdrant']);
    app()->forgetInstance(VectorStore::class);
}

it('rejects a query nested deeper than the configured depth', function () {
    $response = gql('{ __schema { types { fields { type { name } } } } }')->assertOk();

    expect($response->json('errors.0.message'))->toContain('Max query depth')
        ->and($response->json('data'))->toBeNull();
});

it('accepts the deepest query the schema allows: the listing with its dealer', function () {
    expect(config()->integer('lighthouse.security.max_query_depth'))->toBeGreaterThanOrEqual(1);

    $response = gql('{ searchListings(query: "car") { id dealer { id } } }')->assertOk();

    expect($response->json('errors'))->toBeNull()->and($response->json('data.searchListings'))->toBeArray();
});

it('rejects a query more complex than the configured limit, aliasing the search included', function () {
    $fields = 'id title dealer { id name city province }';
    $aliases = implode(' ', array_map(fn (int $i): string => "a{$i}: searchListings(query: \"car\") { {$fields} }", range(1, 6)));

    $response = gql("{ {$aliases} }")->assertOk();

    expect($response->json('errors.0.message'))->toContain('Max query complexity')
        ->and($response->json('data'))->toBeNull();
});

it('accepts one search with every field selected', function () {
    $response = gql('{ searchListings(query: "car") { '.ALL_FIELDS.' } }')->assertOk();

    expect($response->json('errors'))->toBeNull()->and($response->json('data.searchListings'))->toBeArray();
});

it('allows introspection in the testing environment', function () {
    $response = gql('{ __schema { queryType { name } } }')->assertOk();

    expect($response->json('data.__schema.queryType.name'))->toBe('Query');
});

it('refuses introspection when the rule is on', function () {
    config(['lighthouse.security.disable_introspection' => DisableIntrospection::ENABLED]);

    $response = gql('{ __schema { queryType { name } } }')->assertOk();

    expect($response->json('errors.0.message'))->toContain('introspection')
        ->and($response->json('data'))->toBeNull();
});

it('switches introspection off in every environment but local and testing', function (string $environment, int $rule) {
    $previous = $_SERVER['APP_ENV'];
    $_SERVER['APP_ENV'] = $environment;

    try {
        $config = require config_path('lighthouse.php');
    } finally {
        $_SERVER['APP_ENV'] = $previous;
    }

    expect($config['security']['disable_introspection'])->toBe($rule);
})->with([
    'local' => ['local', DisableIntrospection::DISABLED],
    'testing' => ['testing', DisableIntrospection::DISABLED],
    'staging' => ['staging', DisableIntrospection::ENABLED],
    'production' => ['production', DisableIntrospection::ENABLED],
]);

it('answers a batch of queries with 4xx and runs none of them', function () {
    $response = $this->postJson('/graphql', [
        ['query' => '{ searchListings(query: "car") { id } }'],
        ['query' => '{ searchListings(query: "car") { id } }'],
    ]);

    $response->assertStatus(400);
    expect($response->json('errors.0.message'))->toContain('Batched')
        ->and($response->json('data'))->toBeNull();
});

it('still answers a single query sent as a list of one with 4xx', function () {
    $this->postJson('/graphql', [['query' => '{ searchListings(query: "car") { id } }']])->assertStatus(400);
});

it('adds no GraphQL IDE or playground route', function () {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri())->all();

    expect(array_filter($uris, fn (string $uri): bool => str_contains($uri, 'graphql') && $uri !== 'graphql'))->toBe([])
        ->and(array_filter($uris, fn (string $uri): bool => str_contains($uri, 'playground') || str_contains($uri, 'graphiql')))->toBe([]);
});

it('answers 429 as JSON once an address has used up the search rate limit', function () {
    config(['vector.search.rate_limit_per_minute' => 3]);

    foreach (range(1, 3) as $_) {
        gql('{ searchListings(query: "car") { id } }')->assertOk();
    }

    gql('{ searchListings(query: "car") { id } }')
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonStructure(['message']);
});

it('counts the limit per client address and shares the allowance with the REST search', function () {
    config(['vector.search.rate_limit_per_minute' => 1]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->getJson('/api/v1/listings/search?q=car')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->postJson('/graphql', ['query' => '{ searchListings(query: "car") { id } }'])->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.2'])->postJson('/graphql', ['query' => '{ searchListings(query: "car") { id } }'])->assertOk();
});

it('answers JSON whatever the Accept header says, errors included', function () {
    $response = $this->call('POST', '/graphql', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html'], '{"query": "{ searchListings(query: \"car\") { id } }"}');
    $response->assertOk()->assertHeader('Content-Type', 'application/json');

    $broken = $this->call('POST', '/graphql', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html'], '{not json');
    expect($broken->headers->get('Content-Type'))->toContain('application/json')
        ->and($broken->getStatusCode())->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
});

it('answers a throttled request as JSON whatever the Accept header says', function () {
    config(['vector.search.rate_limit_per_minute' => 1]);
    $client = $this->withHeaders(['Accept' => 'text/html']);

    $client->postJson('/graphql', ['query' => '{ searchListings(query: "car") { id } }'])->assertOk();
    $limited = $client->postJson('/graphql', ['query' => '{ searchListings(query: "car") { id } }']);

    expect($limited->getStatusCode())->toBe(429)->and($limited->headers->get('Content-Type'))->toContain('application/json');
});

it('refuses a multipart body: the endpoint reads JSON only', function () {
    $this->post('/graphql', ['operations' => '{"query": "{ searchListings(query: \"car\") { id } }"}', 'map' => '{}'], ['Content-Type' => 'multipart/form-data'])
        ->assertStatus(415);
});

it('hides the exception message and trace of an internal error when debug is off', function () {
    config(['app.debug' => false]);
    breakHybridSearch();

    $response = gql('{ searchListings(query: "car") { id } }')->assertOk();

    expect($response->json('errors.0.message'))->toBe('Internal server error')
        ->and($response->json('errors.0'))->not->toHaveKeys(['trace', 'debugMessage'])
        ->and($response->json('errors.0.extensions'))->not->toHaveKeys(['trace', 'debugMessage'])
        ->and($response->getContent())->not->toContain('Qdrant')->not->toContain('/var/www');
});

it('shows the exception message and trace when debug is on', function () {
    config(['app.debug' => true]);
    breakHybridSearch();

    $response = gql('{ searchListings(query: "car") { id } }')->assertOk();

    expect($response->json('errors.0.extensions.debugMessage'))->toContain('Qdrant')
        ->and($response->json('errors.0.extensions.trace'))->not->toBeEmpty();
});

it('keeps no state between requests: an error of one is not in the next', function () {
    gql('{ searchListings(query: "car", limit: 500) { id } }')->assertOk();

    $response = gql('{ searchListings(query: "car") { id } }')->assertOk();

    expect($response->json('errors'))->toBeNull()->and($response->json('data.searchListings'))->toBeArray();
});
