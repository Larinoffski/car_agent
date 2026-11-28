<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Models\Listing;

final readonly class ListingSearchHit
{
    /**
     * @param  float  $score  Depends on the search mode: ts_rank (full-text), cosine similarity clamped to 0..1 (vector), Reciprocal Rank Fusion score (hybrid).
     */
    public function __construct(
        public Listing $listing,
        public float $score,
    ) {}
}
