<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Indexing\DocumentIndexer;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Listings\Jobs\EmbedListings;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;

// Helpers of the tests in this directory. Each test file requires it, so a file can be run alone.

/**
 * A listing that the searches can find: created, then embedded.
 *
 * @param  array<string, mixed>  $attributes
 */
function agentListing(array $attributes = []): Listing
{
    $listing = Listing::factory()->create($attributes);
    app()->call([new EmbedListings([$listing->id]), 'handle']);

    return $listing;
}

/** A dealer document that the retrieval can find: created and indexed. */
function agentDocument(string $body, ?int $dealerId = null, DocumentTopic $topic = DocumentTopic::Warranty, string $title = 'Dealer policy'): DealerDocument
{
    $document = DealerDocument::factory()->create([
        'dealer_id' => $dealerId ?? Dealer::factory()->create()->id,
        'topic' => $topic,
        'title' => $title,
        'body' => $body,
    ]);
    app(DocumentIndexer::class)->index($document->id);

    return $document;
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
