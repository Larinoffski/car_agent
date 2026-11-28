<?php

namespace App\Modules\Listings\Enums;

/**
 * How GET /api/v1/listings/search matches listings to the query.
 */
enum SearchMode: string
{
    /** PostgreSQL full-text search; the score is the text rank. */
    case Fulltext = 'fulltext';

    /** Nearest embeddings; the score is the cosine similarity. */
    case Vector = 'vector';

    /** Both lists fused with Reciprocal Rank Fusion; the score is the fused rank score. */
    case Hybrid = 'hybrid';
}
