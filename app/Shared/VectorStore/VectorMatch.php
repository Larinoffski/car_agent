<?php

namespace App\Shared\VectorStore;

final readonly class VectorMatch
{
    /**
     * @param  float  $score  Cosine similarity: higher is closer.
     */
    public function __construct(
        public string $key,
        public float $score,
    ) {}
}
