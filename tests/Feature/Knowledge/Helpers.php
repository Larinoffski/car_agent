<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Enums\RetrievalMode;
use App\Modules\Knowledge\Indexing\DocumentIndexer;
use App\Modules\Knowledge\Indexing\IndexResult;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Knowledge\Models\DocumentChunk;
use App\Modules\Knowledge\Retrieval\Passage;
use App\Modules\Knowledge\Retrieval\Retriever;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\FakeEmbedder;
use Illuminate\Support\Facades\DB;

// Helpers of the tests in this directory. Each test file requires it, so a file can be run alone.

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

/** @param  array<string, mixed>  $attributes */
function indexedDocument(string $body, array $attributes = []): DealerDocument
{
    $document = DealerDocument::factory()->create(['body' => $body, ...$attributes]);
    app(DocumentIndexer::class)->index($document->id);

    return $document;
}

/**
 * @return list<Passage>
 */
function retrieve(string $question, int $limit = 5, ?int $dealerId = null, ?DocumentTopic $topic = null, RetrievalMode $mode = RetrievalMode::Hybrid): array
{
    return app(Retriever::class)->retrieve($question, $limit, $dealerId, $topic, $mode);
}

/** @return list<int> */
function chunkIds(array $passages): array
{
    return array_map(fn (Passage $p): int => $p->chunkId, $passages);
}

/** Three paragraphs, each one chunk at size 150 and overlap 0, about three unrelated things. */
function threeTopicBody(): string
{
    return "The zephyr engine is covered by a long powertrain warranty for the first owner of the vehicle.\n\n"
        ."The quasar loan has a fixed interest rate and no penalty for paying the balance off early at all.\n\n"
        .'The nebula shuttle takes customers home while the car is in the workshop for an oil change today.';
}

/** @param  array<string, mixed>  $attributes */
function chunkOf(DealerDocument $document, int $position, string $content, array $attributes = []): DocumentChunk
{
    return DocumentChunk::query()->create([
        'document_id' => $document->id, 'position' => $position, 'content' => $content,
        'start_offset' => 0, 'end_offset' => mb_strlen($content), ...$attributes,
    ]);
}
