<?php

namespace App\Modules\Knowledge\Enums;

/**
 * How the Retriever matches chunks to a question. The same three words as the listing search modes
 * (App\Modules\Listings\Enums\SearchMode); a separate enum, because what a mode means is documented per module.
 */
enum RetrievalMode: string
{
    /** PostgreSQL full-text search over the chunk text; the score is the text rank (`ts_rank`). */
    case Fulltext = 'fulltext';

    /** Nearest chunk embeddings; the score is the cosine similarity, 0 to 1. */
    case Vector = 'vector';

    /** Both lists fused with Reciprocal Rank Fusion; the score is the fused rank score. */
    case Hybrid = 'hybrid';
}
