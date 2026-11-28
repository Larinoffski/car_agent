<?php

return [

    /*
    | How a dealer document is cut into chunks (ADR 0049, docs/rag.md). 'size' is the most characters a chunk holds
    | (a single word longer than that is kept whole), 'overlap' the most characters of whole sentences repeated at
    | the start of the next chunk. Characters, not bytes. A change takes effect at the next `knowledge:index`,
    | which re-chunks every document whose chunks were cut with other values.
    */
    'chunking' => [
        'size' => (int) env('KNOWLEDGE_CHUNK_SIZE', 800),
        'overlap' => (int) env('KNOWLEDGE_CHUNK_OVERLAP', 100),
    ],

    /*
    | Retrieval over the chunks (the Retriever): a full-text list and a vector list, each cut to 'candidates' chunks,
    | fused with Reciprocal Rank Fusion, score = sum of 1 / (rrf_k + rank). Separate from config/search.php, which
    | holds the values measured for listings. The vector query uses the HNSW settings of config/vector.php.
    */
    'retrieval' => [
        'candidates' => (int) env('KNOWLEDGE_RETRIEVAL_CANDIDATES', 50),
        'rrf_k' => (int) env('KNOWLEDGE_RETRIEVAL_RRF_K', 60),
    ],

];
