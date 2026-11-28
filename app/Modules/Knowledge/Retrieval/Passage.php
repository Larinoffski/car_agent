<?php

namespace App\Modules\Knowledge\Retrieval;

final readonly class Passage
{
    /**
     * @param  float  $score  Depends on the mode: ts_rank (full-text), cosine similarity 0 to 1 (vector), Reciprocal Rank Fusion score (hybrid). Comparable within one result only.
     */
    public function __construct(
        public int $chunkId,
        public string $text,
        public float $score,
        public Citation $citation,
    ) {}
}
