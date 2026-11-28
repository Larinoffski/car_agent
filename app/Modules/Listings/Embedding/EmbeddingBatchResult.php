<?php

namespace App\Modules\Listings\Embedding;

final readonly class EmbeddingBatchResult
{
    /**
     * @param  int  $embedded  Vectors written.
     * @param  int  $unchanged  Skipped: the stored hash already matches the current text and model.
     * @param  int  $empty  Skipped: the text yielded an all-zero vector, which the store rejects.
     * @param  list<int>  $emptyIds
     * @param  int  $skipped  Not processed this run: locked by another worker, deleted, or edited while being embedded. A new run picks them up.
     */
    public function __construct(
        public int $embedded = 0,
        public int $unchanged = 0,
        public int $empty = 0,
        public array $emptyIds = [],
        public int $skipped = 0,
    ) {}
}
