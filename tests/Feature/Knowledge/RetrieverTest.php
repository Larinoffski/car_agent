<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Enums\RetrievalMode;
use App\Modules\Knowledge\Indexing\DocumentIndexer;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Knowledge\Retrieval\Passage;
use App\Modules\Knowledge\Retrieval\Retriever;
use App\Modules\Listings\Models\Dealer;
use App\Shared\VectorStore\QdrantVectorStore;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Support\Facades\DB;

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

beforeEach(function () {
    config(['knowledge.chunking.size' => 150, 'knowledge.chunking.overlap' => 0]);
});

it('returns the best passage first, with the citation that locates it in the document', function () {
    $document = indexedDocument(threeTopicBody(), ['title' => 'Warranty guide', 'topic' => DocumentTopic::Warranty]);

    $passages = retrieve('zephyr engine powertrain warranty');

    expect($passages[0]->text)->toContain('zephyr engine')
        ->and($passages[0]->score)->toBeGreaterThan(0)
        ->and($passages[0]->citation->documentId)->toBe($document->id)
        ->and($passages[0]->citation->documentTitle)->toBe('Warranty guide')
        ->and($passages[0]->citation->dealerId)->toBe($document->dealer_id)
        ->and($passages[0]->citation->topic)->toBe(DocumentTopic::Warranty)
        ->and($passages[0]->citation->chunkPosition)->toBe(0)
        ->and($passages[0]->citation->startOffset)->toBe(0)
        ->and($passages[0]->citation->endOffset)->toBe(mb_strlen($passages[0]->text));
});

it('cites offsets that reproduce the passage from the stored body, in PHP and in PostgreSQL', function () {
    $body = "Café Müller предлагает гарантию на пять лет для каждого автомобиля.\n\n".threeTopicBody();
    $document = indexedDocument($body);

    $passages = retrieve('zephyr quasar nebula shuttle loan warranty', limit: 10);
    $stored = DB::table('dealer_documents')->where('id', $document->id)->value('body');

    expect($passages)->not->toBeEmpty();
    foreach ($passages as $passage) {
        $length = $passage->citation->endOffset - $passage->citation->startOffset;

        expect(mb_substr($stored, $passage->citation->startOffset, $length))->toBe($passage->text)
            ->and(DB::scalar('SELECT substr(body, ? + 1, ?) FROM dealer_documents WHERE id = ?', [$passage->citation->startOffset, $length, $document->id]))->toBe($passage->text);
    }
});

it('finds in full-text mode what the text contains and in vector mode what the embedding is close to', function () {
    $unembedded = indexedDocument('zephyr quasar one');
    DB::table('document_chunks')->where('document_id', $unembedded->id)->update(['embedding' => null]);
    $embedded = indexedDocument('zephyr nebula two');

    expect(chunkIds(retrieve('zephyr', mode: RetrievalMode::Fulltext)))->toHaveCount(2)
        ->and(array_map(fn (Passage $p): int => $p->citation->documentId, retrieve('zephyr', mode: RetrievalMode::Vector)))->toBe([$embedded->id])
        ->and(array_map(fn (Passage $p): int => $p->citation->documentId, retrieve('zephyr', mode: RetrievalMode::Hybrid)))->toContain($unembedded->id, $embedded->id);
});

it('scores each mode in its own way', function () {
    indexedDocument('zephyr quasar');

    $fulltext = retrieve('zephyr quasar', mode: RetrievalMode::Fulltext)[0]->score;
    $vector = retrieve('zephyr quasar', mode: RetrievalMode::Vector)[0]->score;
    $hybrid = retrieve('zephyr quasar', mode: RetrievalMode::Hybrid)[0]->score;

    // Cosine similarity of a text with itself; the best chunk of both lists gets 1/(k+1) twice.
    expect($vector)->toEqualWithDelta(1.0, 1e-6)
        ->and($hybrid)->toEqualWithDelta(2 / 61, 1e-9)
        ->and($fulltext)->toBeGreaterThan(0);
});

it('answers in hybrid mode by default', function () {
    indexedDocument(threeTopicBody());

    expect(app(Retriever::class)->retrieve('zephyr engine'))->toEqual(retrieve('zephyr engine'));
});

it('ranks a chunk found by both lists above one found by one list only', function () {
    $both = indexedDocument('zephyr quasar nebula');
    $textOnly = indexedDocument('zephyr quasar nebula');
    DB::table('document_chunks')->where('document_id', $textOnly->id)->update(['embedding' => null]);

    $documents = array_map(fn (Passage $p): int => $p->citation->documentId, retrieve('zephyr quasar nebula'));

    expect($documents)->toBe([$both->id, $textOnly->id]);
});

it('filters by dealer in every mode', function (RetrievalMode $mode) {
    [$one, $two] = [Dealer::factory()->create(), Dealer::factory()->create()];
    $wanted = indexedDocument('zephyr quasar', ['dealer_id' => $one->id]);
    indexedDocument('zephyr quasar', ['dealer_id' => $two->id]);

    $documents = array_map(fn (Passage $p): int => $p->citation->documentId, retrieve('zephyr quasar', dealerId: $one->id, mode: $mode));

    expect($documents)->toBe([$wanted->id]);
})->with([RetrievalMode::Fulltext, RetrievalMode::Vector, RetrievalMode::Hybrid]);

it('filters by topic in every mode', function (RetrievalMode $mode) {
    $wanted = indexedDocument('zephyr quasar', ['topic' => DocumentTopic::Financing]);
    indexedDocument('zephyr quasar', ['topic' => DocumentTopic::Warranty]);

    $documents = array_map(fn (Passage $p): int => $p->citation->documentId, retrieve('zephyr quasar', topic: DocumentTopic::Financing, mode: $mode));

    expect($documents)->toBe([$wanted->id]);
})->with([RetrievalMode::Fulltext, RetrievalMode::Vector, RetrievalMode::Hybrid]);

it('combines the dealer and the topic filter', function () {
    $dealer = Dealer::factory()->create();
    $wanted = indexedDocument('zephyr quasar', ['dealer_id' => $dealer->id, 'topic' => DocumentTopic::Returns]);
    indexedDocument('zephyr quasar', ['dealer_id' => $dealer->id, 'topic' => DocumentTopic::Service]);
    indexedDocument('zephyr quasar', ['topic' => DocumentTopic::Returns]);

    $documents = array_map(fn (Passage $p): int => $p->citation->documentId, retrieve('zephyr quasar', dealerId: $dealer->id, topic: DocumentTopic::Returns));

    expect($documents)->toBe([$wanted->id]);
});

it('honours the limit in every mode', function (RetrievalMode $mode) {
    foreach (range(1, 8) as $i) {
        indexedDocument("zephyr quasar number{$i}");
    }

    expect(retrieve('zephyr quasar', limit: 3, mode: $mode))->toHaveCount(3)
        ->and(retrieve('zephyr quasar', mode: $mode))->toHaveCount(5);
})->with([RetrievalMode::Fulltext, RetrievalMode::Vector, RetrievalMode::Hybrid]);

it('refuses a limit outside 1 to 20', function (int $limit) {
    retrieve('zephyr', limit: $limit);
})->with([0, 21, -1])->throws(InvalidArgumentException::class, 'between 1 and 20');

it('answers from the vector list alone when the question has no full-text terms', function () {
    $document = indexedDocument('what is the');

    // Every word is a stop word of the english configuration: the tsquery is empty and matches nothing.
    expect(retrieve('what is the', mode: RetrievalMode::Fulltext))->toBe([])
        ->and(array_map(fn (Passage $p): int => $p->citation->documentId, retrieve('what is the')))->toBe([$document->id]);
});

it('answers from the full-text list alone when no chunk has an embedding', function () {
    $document = indexedDocument('zephyr quasar');
    DB::table('document_chunks')->update(['embedding' => null, 'embedding_model' => null, 'embedding_hash' => null]);

    $passages = retrieve('zephyr');

    expect(array_map(fn (Passage $p): int => $p->citation->documentId, $passages))->toBe([$document->id])
        ->and($passages[0]->score)->toEqualWithDelta(1 / 61, 1e-9);
});

it('answers with nothing for a question without letters or digits, and when there are no chunks', function () {
    expect(retrieve('zephyr'))->toBe([]);

    indexedDocument('zephyr quasar');

    expect(retrieve('!!!'))->toBe([])
        ->and(retrieve('absentword', mode: RetrievalMode::Fulltext))->toBe([]);
});

it('has no similarity threshold: the vector list always holds the nearest chunks, however far', function () {
    $document = indexedDocument('zephyr quasar');

    $hybrid = retrieve('absentword');

    expect(array_map(fn (Passage $p): int => $p->citation->documentId, $hybrid))->toBe([$document->id])
        ->and($hybrid[0]->score)->toEqualWithDelta(1 / 61, 1e-9);
});

it('keeps the best of two chunks of one document that overlap and drops the other', function () {
    config(['knowledge.chunking.size' => 200, 'knowledge.chunking.overlap' => 100]);
    $sentences = array_map(fn (int $i): string => "Sentence number {$i} says something useful.", range(1, 12));
    $document = indexedDocument(implode(' ', $sentences));

    // Several chunks contain "7", and they overlap one another.
    $containing = DB::select("SELECT id FROM document_chunks WHERE document_id = ? AND content LIKE '%number 7 %' ORDER BY ts_rank(search_vector, websearch_to_tsquery('english', 'sentence number 7')) DESC, id", [$document->id]);
    expect(count($containing))->toBeGreaterThan(1);

    $passages = retrieve('sentence number 7', mode: RetrievalMode::Fulltext);

    expect($passages)->toHaveCount(1)
        ->and($passages[0]->chunkId)->toBe((int) $containing[0]->id);
});

it('returns no two passages of one document that share text, and still fills the limit from the chunks that remain', function () {
    config(['knowledge.chunking.size' => 200, 'knowledge.chunking.overlap' => 100]);
    $sentences = array_map(fn (int $i): string => "Sentence number {$i} says something useful.", range(1, 12));
    indexedDocument(implode(' ', $sentences));

    $passages = retrieve('sentence number says something useful', limit: 3, mode: RetrievalMode::Fulltext);

    expect(count($passages))->toBeGreaterThanOrEqual(2)->toBeLessThanOrEqual(3);
    foreach ($passages as $i => $a) {
        foreach (array_slice($passages, $i + 1) as $b) {
            expect($a->citation->startOffset < $b->citation->endOffset && $b->citation->startOffset < $a->citation->endOffset)->toBeFalse();
        }
    }
});

it('keeps chunks that follow one another without sharing text, and chunks of different documents that share it', function () {
    $sentences = array_map(fn (int $i): string => "Sentence number {$i} says something useful.", range(1, 8));
    $body = implode(' ', $sentences);
    $first = indexedDocument($body);
    $second = indexedDocument($body);

    $passages = retrieve('sentence number says something useful', limit: 20, mode: RetrievalMode::Fulltext);
    $perDocument = collect($passages)->groupBy(fn (Passage $p): int => $p->citation->documentId);

    // With no overlap every chunk of both documents is returned, neighbours included.
    expect($perDocument->get($first->id))->toHaveCount(DB::table('document_chunks')->where('document_id', $first->id)->count())
        ->and($perDocument->get($second->id))->toHaveCount(DB::table('document_chunks')->where('document_id', $second->id)->count())
        ->and(count($passages))->toBeGreaterThan(2);
});

it('is deterministic', function () {
    indexedDocument(threeTopicBody());
    indexedDocument(threeTopicBody());

    expect(retrieve('zephyr engine warranty'))->toEqual(retrieve('zephyr engine warranty'));
});

it('runs the same number of queries whatever the number of passages', function () {
    $count = function (int $documents): int {
        DealerDocument::query()->delete();
        foreach (range(1, $documents) as $i) {
            indexedDocument("zephyr quasar number{$i}");
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        retrieve('zephyr quasar', limit: 20);

        return count(DB::getQueryLog());
    };

    expect($count(2))->toBe($count(12));
});

it('does not read the embedding, the search vector or the body when it loads the passages', function () {
    indexedDocument(threeTopicBody());
    DB::flushQueryLog();
    DB::enableQueryLog();

    retrieve('zephyr quasar nebula', limit: 10);

    $loads = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_starts_with($sql, 'select') && (str_contains($sql, 'from "document_chunks"') || str_contains($sql, 'from "dealer_documents"')));

    expect($loads)->toHaveCount(2);
    foreach ($loads as $sql) {
        expect($sql)->not->toContain('"embedding"')->not->toContain('search_vector')->not->toContain('"body"')->not->toContain('*');
    }
});

it('fails loudly for hybrid and vector search under another vector store than pgvector, and still answers full-text', function () {
    indexedDocument('zephyr quasar');
    app()->instance(VectorStore::class, new QdrantVectorStore);

    expect(fn () => retrieve('zephyr'))->toThrow(RuntimeException::class, 'needs VECTOR_STORE=pgvector')
        ->and(fn () => retrieve('zephyr', mode: RetrievalMode::Vector))->toThrow(RuntimeException::class, 'needs VECTOR_STORE=pgvector')
        ->and(retrieve('zephyr', mode: RetrievalMode::Fulltext))->toHaveCount(1);
});

it('uses the chunking-independent search parser and depth of its own configuration', function () {
    indexedDocument('zephyr quasar');

    config(['knowledge.retrieval.rrf_k' => 10]);

    expect(retrieve('zephyr quasar')[0]->score)->toEqualWithDelta(2 / 11, 1e-9);

    config(['knowledge.retrieval.parser' => 'or']);

    expect(chunkIds(retrieve('zephyr absentword', mode: RetrievalMode::Fulltext)))->toHaveCount(1);

    config(['knowledge.retrieval.parser' => 'websearch']);

    expect(retrieve('zephyr absentword', mode: RetrievalMode::Fulltext))->toBe([]);
});
