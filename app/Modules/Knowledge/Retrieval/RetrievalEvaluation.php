<?php

namespace App\Modules\Knowledge\Retrieval;

use App\Modules\Knowledge\Enums\RetrievalMode;
use App\Shared\Retrieval\RetrievalMetrics;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * Runs golden questions through the Retriever and scores them with the shared metrics at rank k. Chunks are the
 * ranked items; overlapping relevant chunks count as one relevant passage (RelevantSet), and a retrieved chunk is
 * replaced by its passage, a passage counted once. Deterministic for a given database and settings, except that
 * the HNSW index may answer differently after a rebuild (docs/rag.md).
 */
final class RetrievalEvaluation
{
    public function __construct(
        private readonly Retriever $retriever,
        private readonly RelevantPassages $relevant,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * @return list<QuestionResult>
     */
    public function evaluate(GoldenSet $set, RetrievalMode $mode, int $k): array
    {
        $results = [];
        foreach ($set->questions as $question) {
            $results[] = $this->evaluateQuestion($question, $mode, $k)[0];
        }

        return $results;
    }

    /**
     * @return non-empty-list<QuestionResult> One result, in a list so a caller can treat it like evaluate().
     */
    public function evaluateQuestion(GoldenQuestion $question, RetrievalMode $mode, int $k): array
    {
        $relevant = $this->relevant->for($question->rule);
        if ($relevant->documentIds === []) {
            throw new RuntimeException("Golden question [{$question->id}] has no relevant document in this database; the rules assume the documents of `make seed-docs`.");
        }

        $passages = $this->retriever->retrieve($question->question, $k, $question->dealerId, $question->topic, $mode);

        $ranked = [];
        foreach ($passages as $passage) {
            $ranked[] = $relevant->groups[$passage->chunkId] ?? $passage->chunkId;
        }
        $ranked = array_values(array_unique($ranked));
        $groups = $relevant->groupIds();

        $documentHit = array_filter($passages, static fn (Passage $p): bool => in_array($p->citation->documentId, $relevant->documentIds, true)) !== [];
        $answerable = $groups !== [];

        return [new QuestionResult(
            $question->id,
            $question->class,
            $answerable ? RetrievalMetrics::recallAtK($ranked, $groups, $k) : 0.0,
            $answerable ? RetrievalMetrics::reciprocalRankAtK($ranked, $groups, $k) : 0.0,
            $answerable ? RetrievalMetrics::ndcgAtK($ranked, $groups, $k) : 0.0,
            $documentHit ? 1.0 : 0.0,
            $passages === [],
            ! $answerable,
        )];
    }

    /**
     * What a random ranking of the chunks that pass the question's filters would score on the question.
     */
    public function chance(GoldenQuestion $question, int $k): QuestionResult
    {
        $relevant = $this->relevant->for($question->rule);
        if ($relevant->documentIds === []) {
            throw new RuntimeException("Golden question [{$question->id}] has no relevant document in this database; the rules assume the documents of `make seed-docs`.");
        }

        $filtered = $this->db->table('document_chunks AS c')->join('dealer_documents AS d', 'd.id', '=', 'c.document_id');
        if ($question->dealerId !== null) {
            $filtered->where('d.dealer_id', $question->dealerId);
        }
        if ($question->topic !== null) {
            $filtered->where('d.topic', $question->topic->value);
        }

        $pool = (clone $filtered)->count();
        $documentChunks = (clone $filtered)->whereIn('d.id', $relevant->documentIds)->count();
        // Overlapping relevant chunks are one passage: take the others out of the pool.
        $groups = count($relevant->groupIds());
        $pool -= count($relevant->groups) - $groups;

        $expected = ChanceBaseline::expected($pool, $groups, $documentChunks, $k);

        return new QuestionResult($question->id, $question->class, $expected['recall'], $expected['rr'], $expected['ndcg'], $expected['documentHit'], false, $groups === 0);
    }
}
