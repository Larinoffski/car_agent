<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Knowledge\Models\DocumentChunk;
use App\Modules\Listings\Models\Dealer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** @param  array<string, mixed>  $attributes */
function chunkOf(DealerDocument $document, int $position, string $content, array $attributes = []): DocumentChunk
{
    return DocumentChunk::query()->create([
        'document_id' => $document->id, 'position' => $position, 'content' => $content,
        'start_offset' => 0, 'end_offset' => mb_strlen($content), ...$attributes,
    ]);
}

it('stores a document of a dealer with its topic as an enum', function () {
    $document = DealerDocument::factory()->create(['topic' => DocumentTopic::TradeIn, 'title' => 'Trade-in policy']);

    $fresh = DealerDocument::query()->findOrFail($document->id);

    expect($fresh->topic)->toBe(DocumentTopic::TradeIn)
        ->and($fresh->dealer)->toBeInstanceOf(Dealer::class)
        ->and($fresh->content_hash)->toBeNull()
        ->and($fresh->chunked_with)->toBeNull();
});

it('knows the topics a dealership writes about', function () {
    expect(array_column(DocumentTopic::cases(), 'value'))->toBe(['warranty', 'trade_in', 'financing', 'service', 'returns']);
});

it('rejects a topic that is not in the enum', function () {
    DB::table('dealer_documents')->insert([
        'dealer_id' => Dealer::factory()->create()->id, 'topic' => 'gossip', 'title' => 't', 'body' => 'b',
        'created_at' => now(), 'updated_at' => now(),
    ]);
})->throws(QueryException::class);

it('indexes the dealer of a document', function () {
    $index = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE tablename = 'dealer_documents' AND indexdef LIKE '%(dealer_id)%'");

    expect($index)->not->toBeNull();
});

it('deletes the documents of a dealer with the dealer', function () {
    $document = DealerDocument::factory()->create();

    Dealer::query()->whereKey($document->dealer_id)->delete();

    expect(DealerDocument::query()->count())->toBe(0);
});

it('deletes the chunks of a document with the document: a chunk has no life without it', function () {
    $document = DealerDocument::factory()->create();
    chunkOf($document, 0, 'first');
    chunkOf($document, 1, 'second');
    $other = DealerDocument::factory()->create();
    chunkOf($other, 0, 'kept');

    $document->delete();

    expect(DocumentChunk::query()->pluck('content')->all())->toBe(['kept']);
});

it('indexes the document of a chunk and allows one chunk per position', function () {
    $index = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE tablename = 'document_chunks' AND indexdef LIKE '%(document_id, \"position\")%' AND indexdef LIKE '%UNIQUE%'");
    expect($index)->not->toBeNull();

    $document = DealerDocument::factory()->create();
    chunkOf($document, 0, 'first');
    chunkOf($document, 0, 'again');
})->throws(QueryException::class);

it('refuses offsets that do not describe a passage', function (int $start, int $end) {
    chunkOf(DealerDocument::factory()->create(), 0, 'text', ['start_offset' => $start, 'end_offset' => $end]);
})->with([[-1, 4], [5, 5], [6, 5]])->throws(QueryException::class);

it('has an embedding column of the configured size with the same columns as a listing', function () {
    expect(Schema::hasColumns('document_chunks', ['embedding', 'embedding_model', 'embedding_hash', 'embedded_at', 'search_vector']))->toBeTrue();

    $type = DB::selectOne(
        "SELECT format_type(a.atttypid, a.atttypmod) AS type FROM pg_attribute a WHERE a.attrelid = 'document_chunks'::regclass AND a.attname = 'embedding'"
    );

    expect($type->type)->toBe('vector('.config('embedding.dimensions').')');
});

it('indexes the embedding with HNSW over cosine distance and the search vector with GIN', function () {
    $hnsw = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE tablename = 'document_chunks' AND indexname = 'document_chunks_embedding_hnsw'");
    $gin = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE tablename = 'document_chunks' AND indexname = 'document_chunks_search_vector_gin'");

    expect($hnsw->indexdef)->toContain('USING hnsw')->toContain('vector_cosine_ops')
        ->toContain('m=\''.config('vector.pgvector.hnsw.m').'\'')
        ->and($gin->indexdef)->toContain('USING gin');
});

it('registers the chunks as a vector collection', function () {
    expect(config('vector.collections.document_chunks'))->toBe(['table' => 'document_chunks', 'key' => 'id', 'column' => 'embedding']);
});

it('generates search_vector from the content and keeps it current', function () {
    $chunk = chunkOf(DealerDocument::factory()->create(), 0, 'The powertrain warranty covers engines.');
    $matches = fn (string $terms): array => array_map(fn (object $row): int => $row->id, DB::select("SELECT id FROM document_chunks WHERE search_vector @@ plainto_tsquery('english', ?)", [$terms]));

    expect($matches('engine'))->toBe([$chunk->id])
        ->and($matches('transmission'))->toBe([]);

    $chunk->update(['content' => 'Transmissions are covered too.']);

    expect($matches('transmission'))->toBe([$chunk->id])
        ->and($matches('engine'))->toBe([]);
});

it('generates search_vector with the text search configuration that queries parse with', function () {
    $definition = DB::scalar("SELECT pg_get_expr(d.adbin, d.adrelid) FROM pg_attrdef d JOIN pg_attribute a ON a.attrelid = d.adrelid AND a.attnum = d.adnum WHERE d.adrelid = 'document_chunks'::regclass AND a.attname = 'search_vector'");

    expect($definition)->toContain("'".config('search.fulltext.config')."'::regconfig");
});

it('reads chunks without the embedding and the search vector', function () {
    $document = DealerDocument::factory()->create();
    chunkOf($document, 0, 'text');

    $attributes = DocumentChunk::query()->withoutEmbedding()->firstOrFail()->getAttributes();

    expect($attributes)->not->toHaveKeys(['embedding', 'search_vector'])->toHaveKeys(['id', 'document_id', 'position', 'content', 'start_offset', 'end_offset']);
});

it('reads documents without the body when asked to', function () {
    DealerDocument::factory()->create();

    expect(DealerDocument::query()->withoutBody()->firstOrFail()->getAttributes())->not->toHaveKey('body');
});
