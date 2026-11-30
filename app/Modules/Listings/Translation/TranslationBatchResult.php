<?php

namespace App\Modules\Listings\Translation;

final readonly class TranslationBatchResult
{
    /**
     * @param  int  $translated  Translations written: new ones, and ones whose source text or translator model changed (or forced).
     * @param  int  $reembedded  Current translations whose embedding was made again (a new embedder model, or no embedding yet).
     * @param  int  $unchanged  Skipped: the translation and its embedding are both current.
     * @param  int  $empty  Of those written or embedded again, the ones whose text yielded an all-zero vector, which the store rejects: the row has no embedding.
     * @param  int  $skipped  Not processed this run: locked by another worker, deleted, or edited while being translated. A new run picks them up.
     */
    public function __construct(
        public int $translated = 0,
        public int $reembedded = 0,
        public int $unchanged = 0,
        public int $empty = 0,
        public int $skipped = 0,
    ) {}
}
