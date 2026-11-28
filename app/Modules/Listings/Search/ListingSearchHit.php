<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Models\Listing;

final readonly class ListingSearchHit
{
    /**
     * @param  float  $score  Cosine similarity between the query and the listing, clamped to 0..1.
     */
    public function __construct(
        public Listing $listing,
        public float $score,
    ) {}
}
