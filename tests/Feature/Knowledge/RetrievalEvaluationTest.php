<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Enums\RetrievalMode;
use App\Modules\Knowledge\Retrieval\GoldenQuestion;
use App\Modules\Knowledge\Retrieval\Passage;
use App\Modules\Knowledge\Retrieval\RelevanceRule;
use App\Modules\Knowledge\Retrieval\RelevantPassages;
use App\Modules\Knowledge\Retrieval\RetrievalEvaluation;
use App\Modules\Knowledge\Retrieval\Retriever;
use App\Shared\Retrieval\RetrievalMetrics;
use Illuminate\Support\Collection;

require_once __DIR__.'/Helpers.php';

/** @param  non-empty-list<string>  $contains */
function goldenQuestion(string $question, array $contains, ?int $dealerId = null, ?DocumentTopic $topic = null, ?int $ruleDealer = null, ?DocumentTopic $ruleTopic = null): GoldenQuestion
{
    return new GoldenQuestion('q', 'fact', $question, $dealerId, $topic, new RelevanceRule($ruleDealer, $ruleTopic, $contains));
}

function evaluateOne(GoldenQuestion $question, RetrievalMode $mode = RetrievalMode::Hybrid, int $k = 5): Collection
{
    return collect(app(RetrievalEvaluation::class)->evaluateQuestion($question, $mode, $k));
}

beforeEach(function () {
    config(['knowledge.chunking.size' => 150, 'knowledge.chunking.overlap' => 0]);
});

it('resolves the relevant chunks and documents of a rule from the database', function () {
    $wanted = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);
    indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Financing]);

    $set = app(RelevantPassages::class)->for(new RelevanceRule($wanted->dealer_id, DocumentTopic::Warranty, ['ZEPHYR engine']));

    expect($set->documentIds)->toBe([$wanted->id])
        ->and(array_keys($set->groups))->toHaveCount(1)
        ->and(DB::table('document_chunks')->whereIn('id', array_keys($set->groups))->value('content'))->toContain('zephyr engine');
});

it('needs every string in one chunk for a chunk to be relevant, but only in the body for a document', function () {
    $document = indexedDocument(threeTopicBody());

    $set = app(RelevantPassages::class)->for(new RelevanceRule(null, null, ['zephyr engine', 'quasar loan']));

    // The two phrases are in different paragraphs, and with this chunk size in different chunks.
    expect($set->documentIds)->toBe([$document->id])
        ->and($set->groups)->toBe([]);
});

it('treats the relevant chunks that overlap as one relevant passage', function () {
    config(['knowledge.chunking.size' => 200, 'knowledge.chunking.overlap' => 100]);
    $document = indexedDocument(implode(' ', array_map(fn (int $i): string => "Sentence number {$i} says something useful.", range(1, 12))));

    $set = app(RelevantPassages::class)->for(new RelevanceRule(null, null, ['number 7 says']));

    expect(count($set->groups))->toBeGreaterThan(1)
        ->and(count(array_unique($set->groups)))->toBe(1)
        ->and($set->groupIds())->toHaveCount(1);
});

it('scores a retrieval that puts the relevant chunk first with 1 on every metric', function () {
    $document = indexedDocument(threeTopicBody());

    $result = evaluateOne(goldenQuestion('zephyr engine powertrain warranty', ['zephyr engine']))->first();

    expect($result->recall)->toBe(1.0)->and($result->reciprocalRank)->toBe(1.0)->and($result->ndcg)->toBe(1.0)
        ->and($result->documentHit)->toBe(1.0)->and($result->empty)->toBeFalse()->and($result->unanswerable)->toBeFalse();
});

it('scores an overlapping relevant pair as one passage, so a deduplicated result is not penalised', function () {
    config(['knowledge.chunking.size' => 200, 'knowledge.chunking.overlap' => 100]);
    indexedDocument(implode(' ', array_map(fn (int $i): string => "Sentence number {$i} says something useful.", range(1, 12))));

    $result = evaluateOne(goldenQuestion('sentence number 7', ['number 7 says']), RetrievalMode::Fulltext)->first();

    expect($result->recall)->toBe(1.0)->and($result->reciprocalRank)->toBe(1.0);
});

it('scores 0 and marks the question unanswerable when no chunk holds the whole answer, but still counts the document hit', function () {
    indexedDocument(threeTopicBody());

    $result = evaluateOne(goldenQuestion('zephyr engine quasar loan', ['zephyr engine', 'quasar loan']))->first();

    expect($result->recall)->toBe(0.0)->and($result->reciprocalRank)->toBe(0.0)->and($result->ndcg)->toBe(0.0)
        ->and($result->unanswerable)->toBeTrue()->and($result->documentHit)->toBe(1.0);
});

it('marks an empty result, and scores 0 with no document hit', function () {
    indexedDocument(threeTopicBody());

    $result = evaluateOne(goldenQuestion('absentword', ['zephyr engine']), RetrievalMode::Fulltext)->first();

    expect($result->empty)->toBeTrue()->and($result->recall)->toBe(0.0)->and($result->documentHit)->toBe(0.0);
});

it('scores a result that has the document but not the relevant chunk as a document hit with recall 0', function () {
    indexedDocument(threeTopicBody());

    // Retrieval is limited to one passage and the question matches the quasar paragraph best.
    $result = evaluateOne(goldenQuestion('quasar loan fixed interest rate', ['nebula shuttle']), RetrievalMode::Fulltext, k: 1)->first();

    expect($result->recall)->toBe(0.0)->and($result->documentHit)->toBe(1.0);
});

it('hands the filters of the question to the retriever', function () {
    $one = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);
    $two = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Financing]);

    $result = evaluateOne(goldenQuestion('zephyr engine', ['zephyr engine'], $two->dealer_id, DocumentTopic::Financing, $two->dealer_id, DocumentTopic::Financing))->first();

    expect($result->recall)->toBe(1.0);
});

it('refuses a question with no relevant document in the database', function () {
    indexedDocument(threeTopicBody());

    evaluateOne(goldenQuestion('zephyr', ['something the corpus never says']));
})->throws(RuntimeException::class, 'no relevant document');

it('computes its metrics with the shared metric functions over the ranking the retriever returned', function () {
    indexedDocument("The zephyr zephyr zephyr quasar paragraph repeats its word to rank first in every search that asks.\n\nThe zephyr engine is covered by a long powertrain warranty for the first owner of the vehicle.");

    $question = goldenQuestion('zephyr', ['zephyr engine']);
    $ranked = array_map(fn (Passage $p): int => $p->chunkId, app(Retriever::class)->retrieve('zephyr', 5, null, null, RetrievalMode::Fulltext));
    $relevant = app(RelevantPassages::class)->for($question->rule)->groupIds();

    $result = evaluateOne($question, RetrievalMode::Fulltext)->first();

    expect($ranked)->toHaveCount(2)->and($relevant)->toHaveCount(1)
        ->and($result->reciprocalRank)->toBe(0.5)
        ->and($result->reciprocalRank)->toBe(RetrievalMetrics::reciprocalRankAtK($ranked, $relevant, 5))
        ->and($result->recall)->toBe(RetrievalMetrics::recallAtK($ranked, $relevant, 5))
        ->and($result->ndcg)->toBe(RetrievalMetrics::ndcgAtK($ranked, $relevant, 5));
});

it('works out what a random ranking would score: the pool is the chunks that pass the question\'s filters', function () {
    foreach (range(1, 7) as $i) {
        indexedDocument("filler text number{$i} about nothing", ['topic' => DocumentTopic::Returns]);
    }
    $wanted = indexedDocument('zephyr engine paragraph.', ['topic' => DocumentTopic::Warranty]);
    $evaluation = app(RetrievalEvaluation::class);

    // 8 chunks, 1 relevant, k = 5: recall 5/8, document hit 5/8 too (the document is one chunk).
    $unfiltered = $evaluation->chance(goldenQuestion('zephyr', ['zephyr engine']), 5);

    expect($unfiltered->recall)->toEqualWithDelta(5 / 8, 1e-12)
        ->and($unfiltered->documentHit)->toEqualWithDelta(5 / 8, 1e-12)
        ->and($unfiltered->empty)->toBeFalse();

    // Scoped to the warranty topic the pool is that one chunk: chance is certain.
    $scoped = $evaluation->chance(goldenQuestion('zephyr', ['zephyr engine'], null, DocumentTopic::Warranty), 5);

    expect($scoped->recall)->toEqualWithDelta(1.0, 1e-12);
});
