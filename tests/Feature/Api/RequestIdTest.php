<?php

use App\Shared\Llm\LlmTraceContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../Shared/LogCapture.php';

it('echoes a well-formed X-Request-Id of the client', function () {
    $this->getJson('/api/v1/listings', ['X-Request-Id' => 'demo-req-1'])->assertHeader('X-Request-Id', 'demo-req-1');
});

it('generates an id when the client sent none, a different one for every request', function () {
    $first = $this->getJson('/api/v1/listings')->headers->get('X-Request-Id');
    $second = $this->getJson('/api/v1/listings')->headers->get('X-Request-Id');

    expect($first)->toBeString()->and(Str::isUuid($first))->toBeTrue()
        ->and($second)->not->toBe($first);
});

it('replaces an id that is too long or has other characters', function (string $sent) {
    $got = $this->getJson('/api/v1/listings', ['X-Request-Id' => $sent])->headers->get('X-Request-Id');

    expect($got)->not->toBe($sent)->and(Str::isUuid($got))->toBeTrue();
})->with([
    'too long' => [str_repeat('a', 65)],
    'a space' => ['bad id'],
    'a newline' => ["id\nSet-Cookie: x=1"],
    'markup' => ['<script>1</script>'],
]);

it('sets the header on /graphql and on an error response', function () {
    $this->postJson('/graphql', ['query' => '{ __typename }'], ['X-Request-Id' => 'gql-1'])->assertHeader('X-Request-Id', 'gql-1');
    $this->getJson('/api/v1/nothing-here', ['X-Request-Id' => 'err-1'])->assertNotFound()->assertHeader('X-Request-Id', 'err-1');
    $this->postJson('/api/v1/chat', [], ['X-Request-Id' => 'err-2'])->assertStatus(422)->assertHeader('X-Request-Id', 'err-2');
});

it('does not touch other routes', function () {
    $this->get('/up')->assertHeaderMissing('X-Request-Id');
});

it('puts the id in the trace context and in every log line of the request', function () {
    $path = captureLog();
    Route::middleware('api')->get('/api/v1/_probe', function () {
        Log::info('inside the request');

        return response()->json(['trace' => app(LlmTraceContext::class)->requestId]);
    });

    $this->getJson('/api/v1/_probe', ['X-Request-Id' => 'log-1'])->assertJson(['trace' => 'log-1']);

    $records = array_values(array_filter(capturedRecords($path), static fn (array $r): bool => $r['message'] === 'inside the request'));
    expect($records)->toHaveCount(1)->and($records[0]['extra']['request_id'] ?? null)->toBe('log-1');
});

it('does not carry the id of one request into the next one of the same process', function () {
    Route::middleware('api')->get('/api/v1/_probe', fn () => response()->json(['trace' => app(LlmTraceContext::class)->requestId]));

    $this->getJson('/api/v1/_probe', ['X-Request-Id' => 'first-1'])->assertJson(['trace' => 'first-1']);
    // What Octane does between two requests.
    app()->forgetScopedInstances();
    $second = $this->getJson('/api/v1/_probe');

    expect($second->json('trace'))->not->toBe('first-1')->and($second->json('trace'))->toBe($second->headers->get('X-Request-Id'));
});
