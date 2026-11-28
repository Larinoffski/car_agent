<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Knowledge\Models\DocumentChunk;
use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\Transmission;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;

// Helpers of the tests in this directory. Each test file requires it, so a file can be run alone.

// These tests write no embeddings. An HNSW index keeps the entries of rows that a test rolled back until autovacuum
// runs, and enough of them push the live rows of a later test out of the candidates of a vector search (the flaky
// ListingHybridSearchTest, docs/agent.md). The tools are found by full-text search here; the vector side of the
// searches is tested where the searches are.

/**
 * A listing that the full-text side of the search can find.
 *
 * @param  array<string, mixed>  $attributes
 */
function agentListing(array $attributes = []): Listing
{
    return Listing::factory()->create($attributes);
}

/**
 * A dealer document with its one chunk (the whole body, as the chunker cuts a short body), no embedding.
 */
function agentDocument(string $body, ?int $dealerId = null, DocumentTopic $topic = DocumentTopic::Warranty, string $title = 'Dealer policy'): DealerDocument
{
    $document = DealerDocument::factory()->create([
        'dealer_id' => $dealerId ?? Dealer::factory()->create()->id,
        'topic' => $topic,
        'title' => $title,
        'body' => $body,
    ]);
    DealerDocument::query()->whereKey($document->id)->update(['content_hash' => hash('sha256', $body)]);
    DocumentChunk::query()->create(['document_id' => $document->id, 'position' => 0, 'content' => $body, 'start_offset' => 0, 'end_offset' => mb_strlen($body)]);

    return $document;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function camry(array $overrides = []): array
{
    return [
        'title' => '2019 Toyota Camry', 'make' => 'Toyota', 'model' => 'Camry', 'year' => 2019, 'mileage_km' => 60000,
        'price_cents' => 2500000, 'body_type' => BodyType::Sedan, 'transmission' => Transmission::Automatic,
        'fuel_type' => FuelType::Gasoline, 'description' => 'One careful owner, winter tyres included.',
        ...$overrides,
    ];
}

/**
 * @return array<string, mixed>
 */
function decodeToolContent(string $content): array
{
    /** @var array<string, mixed> */
    return json_decode($content, true, 32, JSON_THROW_ON_ERROR);
}

/** @return int the number of SQL statements run by $callback */
function agentQueriesDuring(Closure $callback): int
{
    $count = 0;
    DB::listen(function () use (&$count) {
        $count++;
    });
    $callback();

    return $count;
}
