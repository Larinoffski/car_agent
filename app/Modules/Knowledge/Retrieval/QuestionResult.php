<?php

namespace App\Modules\Knowledge\Retrieval;

/**
 * The outcome of one golden question in one mode.
 */
final readonly class QuestionResult
{
    /**
     * @param  float  $documentHit  1 when a relevant document was among the retrieved passages (whatever chunk of it), else 0; for the chance baseline the probability of it.
     * @param  bool  $empty  The retrieval returned nothing.
     * @param  bool  $unanswerable  No chunk of the index holds the whole answer (the chunking cut it), so the chunk metrics are 0 by definition.
     */
    public function __construct(
        public string $id,
        public string $class,
        public float $recall,
        public float $reciprocalRank,
        public float $ndcg,
        public float $documentHit,
        public bool $empty,
        public bool $unanswerable,
    ) {}
}
