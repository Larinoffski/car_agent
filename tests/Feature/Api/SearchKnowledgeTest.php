<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Indexing\DocumentIndexer;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Listings\Models\Dealer;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Support\Facades\DB;
use Spectator\Spectator;

/**
 * @param  array<string, mixed>  $attributes
 */
function knowledgeDocument(string $body, array $attributes = []): DealerDocument
{
    config(['knowledge.chunking.size' => 150, 'knowledge.chunking.overlap' => 0]);
    $document = DealerDocument::factory()->create(['body' => $body, ...$attributes]);
    app(DocumentIndexer::class)->index($document->id);

    return $document;
}

beforeEach(function () {
    // Pinned: the scores below are those of RRF with k = 60 and the parser is the one of the AND semantics.
    config(['knowledge.retrieval.parser' => 'websearch', 'knowledge.retrieval.rrf_k' => 60]);
});

/** @return list<int> Document ids of the passages, in order. */
function knowledgeDocumentIds(string $uri): array
{
    return array_column(array_column(test()->getJson($uri)->assertOk()->assertValidResponse(200)->json('data'), 'citation'), 'document_id');
}

it('returns passages with their citations and says in meta.mode that it answered in hybrid mode', function () {
    $document = knowledgeDocument('The zephyr engine has a long warranty.', ['title' => 'Warranty guide', 'topic' => DocumentTopic::Warranty]);

    $response = $this->getJson('/api/v1/knowledge/search?q=zephyr+engine+warranty')->assertOk()->assertValidResponse(200);

    expect($response->json('meta.mode'))->toBe('hybrid')
        ->and($response->json('data.0.text'))->toBe('The zephyr engine has a long warranty.')
        ->and($response->json('data.0.score'))->toEqualWithDelta(2 / 61, 1e-9)
        ->and($response->json('data.0.citation'))->toBe([
            'document_id' => $document->id, 'document_title' => 'Warranty guide', 'dealer_id' => $document->dealer_id,
            'topic' => 'warranty', 'chunk_position' => 0, 'start_offset' => 0, 'end_offset' => 38,
            'content_hash' => hash('sha256', 'The zephyr engine has a long warranty.'),
        ]);
});

it('cites the hash of the body the chunks were cut from, so an edit after indexing is detectable', function () {
    $document = knowledgeDocument('The zephyr engine has a long warranty.');
    $indexedHash = hash('sha256', 'The zephyr engine has a long warranty.');
    DealerDocument::query()->whereKey($document->id)->update(['body' => 'Edited: nothing about the engine is left here.']);

    $citation = $this->getJson('/api/v1/knowledge/search?q=zephyr+engine+warranty')->assertOk()->assertValidResponse(200)->json('data.0.citation');
    $currentHash = hash('sha256', (string) DB::table('dealer_documents')->where('id', $document->id)->value('body'));

    expect($citation['content_hash'])->toBe($indexedHash)->not->toBe($currentHash);
});

it('cites offsets that reproduce every returned passage from the stored body', function () {
    $document = knowledgeDocument("Первый абзац про гарантию на двигатель zephyr.\n\nThe quasar loan has a fixed rate.\n\nThe nebula shuttle is free for all customers of the workshop today.");

    $data = $this->getJson('/api/v1/knowledge/search?q=zephyr+quasar+nebula&limit=10')->assertOk()->assertValidResponse(200)->json('data');
    $body = (string) DB::table('dealer_documents')->where('id', $document->id)->value('body');

    expect($data)->not->toBeEmpty();
    foreach ($data as $passage) {
        $citation = $passage['citation'];

        expect(mb_substr($body, $citation['start_offset'], $citation['end_offset'] - $citation['start_offset']))->toBe($passage['text']);
    }
});

it('answers each mode with its own score and reports the mode', function (string $mode) {
    knowledgeDocument('zephyr quasar');

    $response = $this->getJson("/api/v1/knowledge/search?q=zephyr+quasar&mode={$mode}")->assertOk()->assertValidResponse(200);

    expect($response->json('meta.mode'))->toBe($mode)
        ->and($response->json('data.0.score'))->toBeNumeric()->toBeGreaterThan(0)
        ->and($response->json('data.0.citation.document_id'))->toBeInt();
})->with(['fulltext', 'vector', 'hybrid']);

it('filters by dealer and by topic in every mode', function (string $mode) {
    [$one, $two] = [Dealer::factory()->create(), Dealer::factory()->create()];
    $wanted = knowledgeDocument('zephyr quasar', ['dealer_id' => $one->id, 'topic' => DocumentTopic::Financing]);
    knowledgeDocument('zephyr quasar', ['dealer_id' => $two->id, 'topic' => DocumentTopic::Financing]);
    knowledgeDocument('zephyr quasar', ['dealer_id' => $one->id, 'topic' => DocumentTopic::Warranty]);

    expect(knowledgeDocumentIds("/api/v1/knowledge/search?q=zephyr+quasar&mode={$mode}&dealer_id={$one->id}&topic=financing"))->toBe([$wanted->id]);
})->with(['fulltext', 'vector', 'hybrid']);

it('returns 5 passages by default and honours limit up to 20', function () {
    foreach (range(1, 22) as $i) {
        knowledgeDocument("zephyr quasar number{$i}");
    }

    expect(knowledgeDocumentIds('/api/v1/knowledge/search?q=zephyr+quasar'))->toHaveCount(5)
        ->and(knowledgeDocumentIds('/api/v1/knowledge/search?q=zephyr+quasar&limit=3'))->toHaveCount(3)
        ->and(knowledgeDocumentIds('/api/v1/knowledge/search?q=zephyr+quasar&limit=20'))->toHaveCount(20);
});

it('answers a q without letters or digits with an empty list', function () {
    knowledgeDocument('zephyr quasar');

    $this->getJson('/api/v1/knowledge/search?q=!!!')
        ->assertOk()
        ->assertValidResponse(200)
        ->assertExactJson(['data' => [], 'meta' => ['mode' => 'hybrid']]);
});

it('rejects a missing or blank q with 422', function (string $query) {
    $this->getJson("/api/v1/knowledge/search{$query}")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors('q');
})->with(['missing' => [''], 'empty' => ['?q='], 'blank' => ['?q=+++']]);

it('accepts a q of exactly 200 characters and rejects one of 201', function () {
    $this->getJson('/api/v1/knowledge/search?q='.str_repeat('a', 200))->assertOk()->assertValidResponse(200);
    $this->getJson('/api/v1/knowledge/search?q='.str_repeat('a', 201))->assertUnprocessable()->assertJsonValidationErrors('q');
});

it('rejects a NUL byte in q with 422', function (string $value) {
    $this->getJson("/api/v1/knowledge/search?q={$value}")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors('q');
})->with(['NUL' => '%00', 'NUL inside' => 'su%00v', 'NUL at the end' => 'suv%00']);

it('rejects invalid UTF-8 in q with 422', function (string $value) {
    // Spectator cannot JSON-encode these bytes when it checks the request, so it is switched off here.
    Spectator::reset();

    $this->getJson("/api/v1/knowledge/search?q={$value}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('q');
})->with(['bytes' => '%FF', 'truncated sequence' => 'su%E3%81']);

it('rejects a bad limit, mode, topic or dealer with 422', function (string $query, string $field) {
    $this->getJson("/api/v1/knowledge/search?q=car&{$query}")
        ->assertUnprocessable()
        ->assertValidResponse(422)
        ->assertJsonValidationErrors($field);
})->with([
    'limit zero' => ['limit=0', 'limit'],
    'limit 21' => ['limit=21', 'limit'],
    'limit text' => ['limit=many', 'limit'],
    'mode' => ['mode=semantic', 'mode'],
    'mode case' => ['mode=HYBRID', 'mode'],
    'topic' => ['topic=gossip', 'topic'],
    'dealer_id zero' => ['dealer_id=0', 'dealer_id'],
    'dealer_id text' => ['dealer_id=abc', 'dealer_id'],
]);

it('runs the same number of queries whatever the number of passages, in every mode', function (string $mode) {
    $count = function (int $documents) use ($mode): int {
        DealerDocument::query()->delete();
        foreach (range(1, $documents) as $i) {
            knowledgeDocument("zephyr quasar number{$i}");
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/v1/knowledge/search?q=zephyr+quasar&limit=20&mode={$mode}")->assertOk();

        return count(DB::getQueryLog());
    };

    expect($count(3))->toBe($count(12));
})->with(['fulltext', 'vector', 'hybrid']);

it('does not return the embedding, the search vector or the document body', function () {
    knowledgeDocument('zephyr quasar');

    $data = $this->getJson('/api/v1/knowledge/search?q=zephyr')->assertOk()->json('data.0');

    expect($data)->not->toHaveKeys(['embedding', 'search_vector', 'body'])
        ->and($data['citation'])->not->toHaveKeys(['embedding', 'search_vector', 'body']);
});

it('fails loudly in hybrid and vector mode when the vector store is not pgvector, and keeps fulltext mode working', function () {
    $document = knowledgeDocument('zephyr quasar');
    config(['vector.store' => 'qdrant']);
    app()->forgetInstance(VectorStore::class);

    $this->getJson('/api/v1/knowledge/search?q=zephyr&mode=hybrid')->assertStatus(500)->assertValidResponse(500);
    $this->getJson('/api/v1/knowledge/search?q=zephyr&mode=vector')->assertStatus(500)->assertValidResponse(500);

    expect(knowledgeDocumentIds('/api/v1/knowledge/search?q=zephyr&mode=fulltext'))->toBe([$document->id]);
});

it('answers 429 as JSON once an address has used up the search rate limit', function () {
    config(['vector.search.rate_limit_per_minute' => 3]);

    foreach (range(1, 3) as $_) {
        $this->getJson('/api/v1/knowledge/search?q=car')->assertOk();
    }

    $this->getJson('/api/v1/knowledge/search?q=car')
        ->assertStatus(429)
        ->assertValidResponse(429)
        ->assertHeader('Retry-After')
        ->assertJsonStructure(['message']);
});

it('counts the limit per client address and apart from the listing search', function () {
    config(['vector.search.rate_limit_per_minute' => 1]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->getJson('/api/v1/knowledge/search?q=car')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->getJson('/api/v1/knowledge/search?q=car')->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.2'])->getJson('/api/v1/knowledge/search?q=car')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->getJson('/api/v1/listings/search?q=car')->assertOk();
});
