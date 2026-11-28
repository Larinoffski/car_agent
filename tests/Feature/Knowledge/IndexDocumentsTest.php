<?php

use App\Modules\Knowledge\Indexing\DocumentIndexer;
use App\Modules\Knowledge\Indexing\IndexResult;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Knowledge\Models\DocumentChunk;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\EmbeddingHash;
use App\Shared\Embedding\FakeEmbedder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A real embedder wrapped to count calls. A text containing BADDIM gets a vector of the wrong size, which the
 * store refuses: a way to make the write step fail halfway.
 */
class KnowledgeSpyEmbedder implements Embedder
{
    /** @var list<list<string>> */
    public array $calls = [];

    /** Runs while embed() is "waiting for the provider": a place to change data under the indexer's feet. */
    public ?Closure $duringEmbed = null;

    public function __construct(private readonly FakeEmbedder $inner, private readonly string $model = 'fake-hash-v1') {}

    public function embed(array $texts): array
    {
        $this->calls[] = $texts;
        if ($this->duringEmbed !== null) {
            ($this->duringEmbed)();
        }

        return array_map(
            fn (string $text, array $vector): array => str_contains($text, 'BADDIM') ? [1.0, 0.0] : $vector,
            $texts,
            $this->inner->embed($texts),
        );
    }

    public function dimensions(): int
    {
        return $this->inner->dimensions();
    }

    public function model(): string
    {
        return $this->model;
    }

    public function embeddedTexts(): int
    {
        return array_sum(array_map('count', $this->calls));
    }
}

function knowledgeEmbedder(string $model = 'fake-hash-v1'): KnowledgeSpyEmbedder
{
    $spy = new KnowledgeSpyEmbedder(new FakeEmbedder(config()->integer('embedding.dimensions')), $model);
    app()->instance(Embedder::class, $spy);

    return $spy;
}

function chunkingOf(int $size, int $overlap): void
{
    config(['knowledge.chunking.size' => $size, 'knowledge.chunking.overlap' => $overlap]);
}

/** The indexer is resolved per call, so it reads the chunking config and the embedder of the moment. */
function indexDocuments(bool $force = false): IndexResult
{
    return app(DocumentIndexer::class)->indexAll($force);
}

/** @param  array<string, mixed>  $attributes */
function sentencesDocument(int $count = 12, array $attributes = []): DealerDocument
{
    $sentences = array_map(fn (int $i): string => "Sentence number {$i} says something useful.", range(1, $count));

    return DealerDocument::factory()->create(['body' => implode(' ', $sentences), ...$attributes]);
}

/** @return list<string> */
function chunkContents(DealerDocument $document): array
{
    return DocumentChunk::query()->where('document_id', $document->id)->orderBy('position')->pluck('content')->all();
}

/** @return list<string> The stored vectors of the document's chunks as text, in chunk order. */
function chunkVectors(DealerDocument $document): array
{
    return array_column(DB::select('SELECT embedding::text AS vector FROM document_chunks WHERE document_id = ? ORDER BY position', [$document->id]), 'vector');
}

/** @return list<string> the data-changing statements run by $callback */
function indexWritesDuring(Closure $callback): array
{
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(update|insert|delete)/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    $callback();

    return $writes;
}

beforeEach(function () {
    chunkingOf(200, 40);
});

it('chunks and embeds a document, storing offsets, vectors, model, hash and time', function () {
    $spy = knowledgeEmbedder();
    $document = sentencesDocument(12);

    $result = indexDocuments();

    $chunks = DocumentChunk::query()->where('document_id', $document->id)->orderBy('position')->get();
    $fresh = DealerDocument::query()->findOrFail($document->id);

    expect($result->documentsChunked)->toBe(1)->and($result->chunksEmbedded)->toBe($chunks->count())
        ->and($chunks->count())->toBeGreaterThan(1)
        ->and($spy->calls)->toHaveCount(1)
        ->and($fresh->content_hash)->toBe(hash('sha256', $document->body))
        ->and($fresh->chunked_with)->toBe('200:40');

    foreach ($chunks as $i => $chunk) {
        expect($chunk->position)->toBe($i)
            ->and(mb_substr($document->body, $chunk->start_offset, $chunk->end_offset - $chunk->start_offset))->toBe($chunk->content)
            ->and($chunk->embedding_model)->toBe('fake-hash-v1')
            ->and($chunk->embedding_hash)->toBe(EmbeddingHash::of('fake-hash-v1', $chunk->content))
            ->and($chunk->embedded_at)->not->toBeNull();
    }
    expect(DB::table('document_chunks')->whereNotNull('embedding')->count())->toBe($chunks->count());
});

it('stores offsets that reproduce every chunk from the body inside PostgreSQL, for multi-byte text too', function () {
    knowledgeEmbedder();
    DealerDocument::factory()->create(['body' => "Café Müller предлагает гарантию на пять лет. 日本語のテキストもあります。 Rocket 🚗🚙 ride is free.\n\n"
        .str_repeat('Ünïcödé séntence ñumber one. ', 20)]);
    sentencesDocument(12);

    indexDocuments();

    $mismatches = DB::scalar('SELECT count(*) FROM document_chunks c JOIN dealer_documents d ON d.id = c.document_id WHERE substr(d.body, c.start_offset + 1, c.end_offset - c.start_offset) <> c.content');

    expect(DB::table('document_chunks')->count())->toBeGreaterThan(4)
        ->and($mismatches)->toBe(0);
});

it('gives a document shorter than the chunk size one chunk, and an empty body none', function () {
    $spy = knowledgeEmbedder();
    $short = DealerDocument::factory()->create(['body' => 'A short policy.']);
    $empty = DealerDocument::factory()->create(['body' => " \n\n "]);

    $result = indexDocuments();

    expect(chunkContents($short))->toBe(['A short policy.'])
        ->and(chunkContents($empty))->toBe([])
        ->and($result->documentsChunked)->toBe(2)
        ->and($spy->embeddedTexts())->toBe(1)
        ->and(DealerDocument::query()->findOrFail($empty->id)->content_hash)->toBe(hash('sha256', " \n\n "));
});

it('does nothing on a second run: no chunking, no embedder call and no write', function () {
    $spy = knowledgeEmbedder();
    sentencesDocument(12);
    sentencesDocument(8);
    indexDocuments();
    $spy->calls = [];
    $stored = DB::table('document_chunks')->orderBy('id')->pluck('embedded_at', 'id')->all();

    $result = null;
    $writes = indexWritesDuring(function () use (&$result) {
        $result = indexDocuments();
    });

    expect($result->documentsUnchanged)->toBe(2)->and($result->documentsChunked)->toBe(0)
        ->and($result->chunksEmbedded)->toBe(0)->and($result->chunksUnchanged)->toBe(DocumentChunk::query()->count())
        ->and($spy->calls)->toBe([])
        ->and($writes)->toBe([])
        ->and(DB::table('document_chunks')->orderBy('id')->pluck('embedded_at', 'id')->all())->toBe($stored);
});

it('re-chunks only the document whose body changed and leaves the chunks of the others untouched', function () {
    knowledgeEmbedder();
    $changed = sentencesDocument(12);
    $other = sentencesDocument(12);
    indexDocuments();
    $otherIds = DocumentChunk::query()->where('document_id', $other->id)->orderBy('id')->pluck('id')->all();

    DealerDocument::query()->whereKey($changed->id)->update(['body' => $changed->body.' A new final sentence has arrived.']);
    $result = indexDocuments();

    expect($result->documentsChunked)->toBe(1)->and($result->documentsUnchanged)->toBe(1)
        ->and(DocumentChunk::query()->where('document_id', $other->id)->orderBy('id')->pluck('id')->all())->toBe($otherIds)
        ->and(chunkContents($changed)[array_key_last(chunkContents($changed))])->toContain('A new final sentence has arrived.');
});

it('replaces the chunks of a changed document by the chunks of its new body, with no old chunk left', function () {
    knowledgeEmbedder();
    $document = sentencesDocument(12);
    indexDocuments();
    $new = "Completely different text. It has two sentences.\n\n".str_repeat('Another long sentence goes here to fill space. ', 10);

    DealerDocument::query()->whereKey($document->id)->update(['body' => $new]);
    indexDocuments();

    $chunks = DocumentChunk::query()->where('document_id', $document->id)->orderBy('position')->get();

    expect($chunks->pluck('position')->all())->toBe(range(0, $chunks->count() - 1))
        ->and($chunks->contains(fn (DocumentChunk $c): bool => str_contains($c->content, 'Sentence number')))->toBeFalse();
    foreach ($chunks as $chunk) {
        expect(mb_substr($new, $chunk->start_offset, $chunk->end_offset - $chunk->start_offset))->toBe($chunk->content);
    }
});

it('does not re-embed a chunk whose text did not change, and carries its vector over', function () {
    $spy = knowledgeEmbedder();
    chunkingOf(200, 0);
    $document = sentencesDocument(12);
    indexDocuments();
    $before = DocumentChunk::query()->where('document_id', $document->id)->orderBy('position')->get();
    $vectorsBefore = chunkVectors($document);
    $spy->calls = [];

    DealerDocument::query()->whereKey($document->id)->update(['body' => str_replace('number 12 says', 'number 12 now says', $document->body)]);
    $result = indexDocuments();

    $vectorsAfter = chunkVectors($document);
    $after = chunkContents($document);

    expect($result->documentsChunked)->toBe(1)
        ->and($spy->embeddedTexts())->toBe(1)
        ->and($spy->calls[0][0])->toContain('number 12 now says')
        ->and($result->chunksEmbedded)->toBe(1)->and($result->chunksReused)->toBe($before->count() - 1)
        ->and(array_slice($after, 0, -1))->toBe($before->take($before->count() - 1)->pluck('content')->all())
        ->and(array_slice($vectorsAfter, 0, -1))->toBe(array_slice($vectorsBefore, 0, -1));
});

it('re-embeds every chunk when the model string changes, without re-chunking', function () {
    knowledgeEmbedder('fake-hash-v1');
    $document = sentencesDocument(12);
    indexDocuments();
    $ids = DocumentChunk::query()->orderBy('id')->pluck('id')->all();

    $newModel = knowledgeEmbedder('fake-hash-v2');
    $result = indexDocuments();

    expect($result->documentsChunked)->toBe(0)->and($result->documentsRefreshed)->toBe(1)
        ->and($result->chunksEmbedded)->toBe(count($ids))
        ->and($newModel->embeddedTexts())->toBe(count($ids))
        ->and(DocumentChunk::query()->orderBy('id')->pluck('id')->all())->toBe($ids)
        ->and(DocumentChunk::query()->pluck('embedding_model')->unique()->all())->toBe(['fake-hash-v2'])
        ->and(DocumentChunk::query()->where('document_id', $document->id)->get()->every(fn (DocumentChunk $c): bool => $c->embedding_hash === EmbeddingHash::of('fake-hash-v2', $c->content)))->toBeTrue();
});

it('re-chunks every document when the chunk size or overlap changes', function () {
    knowledgeEmbedder();
    $document = sentencesDocument(12);
    indexDocuments();
    $count = DocumentChunk::query()->count();

    chunkingOf(400, 40);
    $result = indexDocuments();

    expect($result->documentsChunked)->toBe(1)
        ->and(DocumentChunk::query()->count())->toBeLessThan($count)
        ->and(DealerDocument::query()->findOrFail($document->id)->chunked_with)->toBe('400:40');

    chunkingOf(400, 80);

    expect(indexDocuments()->documentsChunked)->toBe(1)
        ->and(DealerDocument::query()->findOrFail($document->id)->chunked_with)->toBe('400:80');
});

it('re-chunks and re-embeds everything with force', function () {
    $spy = knowledgeEmbedder();
    sentencesDocument(12);
    indexDocuments();
    $count = DocumentChunk::query()->count();
    $spy->calls = [];

    $result = indexDocuments(force: true);

    expect($result->documentsChunked)->toBe(1)->and($spy->embeddedTexts())->toBe($count)->and($result->chunksReused)->toBe(0);
});

it('writes nothing when the write step fails halfway: the old chunks stay, never a mix', function () {
    $spy = knowledgeEmbedder();
    $document = sentencesDocument(12);
    indexDocuments();
    $old = chunkContents($document);
    $oldHash = DealerDocument::query()->findOrFail($document->id)->content_hash;

    DealerDocument::query()->whereKey($document->id)->update(['body' => 'Fresh start. BADDIM '.str_repeat('Another long sentence goes here to fill space. ', 10)]);

    expect(fn () => indexDocuments())->toThrow(InvalidArgumentException::class);

    expect(chunkContents($document))->toBe($old)
        ->and(DealerDocument::query()->findOrFail($document->id)->content_hash)->toBe($oldHash);
});

it('embeds outside any transaction the indexer opens', function () {
    $spy = knowledgeEmbedder();
    sentencesDocument(12);
    $level = null;
    $spy->duringEmbed = function () use (&$level) {
        // The test runs inside one transaction (RefreshDatabase), so that is the baseline level.
        $level = DB::transactionLevel();
    };
    $baseline = DB::transactionLevel();

    indexDocuments();

    expect($level)->toBe($baseline);
});

it('skips a document that was edited while its chunks were being embedded, and picks it up next run', function () {
    $spy = knowledgeEmbedder();
    $document = sentencesDocument(12);
    $spy->duringEmbed = function () use ($document) {
        DealerDocument::query()->whereKey($document->id)->update(['body' => 'Edited during the embed call. '.$document->body]);
    };

    $result = indexDocuments();

    expect($result->documentsSkipped)->toBe(1)->and($result->documentsChunked)->toBe(0)
        ->and(DocumentChunk::query()->where('document_id', $document->id)->count())->toBe(0)
        ->and(DealerDocument::query()->findOrFail($document->id)->content_hash)->toBeNull();

    $spy->duringEmbed = null;
    $next = indexDocuments();

    expect($next->documentsChunked)->toBe(1)->and($next->documentsSkipped)->toBe(0)
        ->and(chunkContents($document)[0])->toStartWith('Edited during the embed call.');
});

it('reads no stored vector when a document is indexed for the first time', function () {
    knowledgeEmbedder();
    sentencesDocument(12);

    DB::enableQueryLog();
    indexDocuments();
    $selectsWithVector = collect(DB::getQueryLog())->filter(fn (array $q) => str_starts_with($q['query'], 'select') && str_contains($q['query'], 'embedding::text'))->count();

    expect($selectsWithVector)->toBe(0);
});

it('indexes a single document by id', function () {
    $spy = knowledgeEmbedder();
    $one = sentencesDocument(12);
    sentencesDocument(12);

    $result = app(DocumentIndexer::class)->index($one->id);

    expect($result->documentsChunked)->toBe(1)
        ->and(DocumentChunk::query()->distinct()->pluck('document_id')->all())->toBe([$one->id]);
});

it('counts a document that does not exist as skipped', function () {
    knowledgeEmbedder();

    expect(app(DocumentIndexer::class)->index(999999)->documentsSkipped)->toBe(1);
});

it('logs the counts of every run at info level', function () {
    knowledgeEmbedder();
    sentencesDocument(12);
    Log::spy();

    indexDocuments();

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === 'Dealer documents indexed.' && $context['documents_chunked'] === 1);
});
