<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Models\ListingTranslation;

final readonly class ListingSearchHit
{
    /**
     * @param  float  $score  Depends on the search mode: ts_rank (full-text), cosine similarity clamped to 0..1 (vector), Reciprocal Rank Fusion score (hybrid).
     * @param  ListingTranslation|null  $translation  The translation that was searched, for a search in a language other than English; the listing is always the English original.
     */
    public function __construct(
        public Listing $listing,
        public float $score,
        public ?ListingTranslation $translation = null,
    ) {}
}
