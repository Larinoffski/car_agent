<?php

return [

    /*
    | How a dealer document is cut into chunks (ADR 0049, docs/rag.md). 'size' is the most characters a chunk holds
    | (a single word longer than that is kept whole), 'overlap' the most characters of whole sentences repeated at
    | the start of the next chunk. Characters, not bytes. A change takes effect at the next `knowledge:index`,
    | which re-chunks every document whose chunks were cut with other values. 400 and 100 are chosen by the
    | comparison in docs/rag.md (ADR 0049).
    */
    'chunking' => [
        'size' => (int) env('KNOWLEDGE_CHUNK_SIZE', 400),
        'overlap' => (int) env('KNOWLEDGE_CHUNK_OVERLAP', 100),
    ],

    /*
    | Retrieval over the chunks (the Retriever): a full-text list and a vector list, each cut to 'candidates' chunks,
    | fused with Reciprocal Rank Fusion, score = sum of 1 / (rrf_k + rank). Separate from config/search.php, which
    | holds the values measured for listings. 'parser' turns the question into a tsquery: 'websearch' (every term
    | must occur in the chunk) or 'or' (any term; more terms rank higher), see App\Shared\Search\FullTextParser. The
    | text search configuration is search.fulltext.config. The vector query uses the HNSW settings of
    | config/vector.php. The choices and their measurements are in docs/rag.md.
    */
    'retrieval' => [
        'candidates' => (int) env('KNOWLEDGE_RETRIEVAL_CANDIDATES', 50),
        'rrf_k' => (int) env('KNOWLEDGE_RETRIEVAL_RRF_K', 10),
        'parser' => env('KNOWLEDGE_RETRIEVAL_PARSER', 'or'),
    ],

];
