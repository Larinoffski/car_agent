<?php

return [

    /*
    | Vector store implementation (ADR 0022): pgvector, elasticsearch (stub), qdrant (stub).
    */
    'store' => env('VECTOR_STORE', 'pgvector'),

    /*
    | pgvector collections. The embedding lives as a column on the owning table:
    | 'name' => ['table' => ..., 'key' => <key column>, 'column' => <vector column>].
    */
    'collections' => [
        'listings' => ['table' => 'listings', 'key' => 'id', 'column' => 'embedding'],
        'listing_translations' => ['table' => 'listing_translations', 'key' => 'id', 'column' => 'embedding'],
        'document_chunks' => ['table' => 'document_chunks', 'key' => 'id', 'column' => 'embedding'],
    ],

    /*
    | pgvector settings. 'hnsw' are the index build parameters: changing them means rebuilding the index.
    | The dimension of the embedding column comes from config/embedding.php; changing it needs a migration.
    | The rest is applied by PgvectorStore to every nearest-neighbour query (transaction-local, so it never
    | leaks into a long-lived connection): 'ef_search' is the size of the candidate list of an HNSW scan,
    | 'iterative_scan' (off, relaxed_order, strict_order) keeps scanning the index when a filter leaves fewer
    | than LIMIT rows. The values and their measurements are in docs/vector-search.md.
    */
    'pgvector' => [
        'hnsw' => ['m' => 16, 'ef_construction' => 64],
        'ef_search' => (int) env('VECTOR_EF_SEARCH', 40),
        'iterative_scan' => env('VECTOR_ITERATIVE_SCAN', 'relaxed_order'),
    ],

    /*
    | GET /api/v1/listings/search and GET /api/v1/knowledge/search are public and every call runs the embedder and an
    | index scan, so each is rate limited per client address (limiters 'listing-search' and 'knowledge-search', see
    | AppServiceProvider): the same allowance, counted separately.
    */
    'search' => [
        'rate_limit_per_minute' => (int) env('SEARCH_RATE_LIMIT_PER_MINUTE', 60),
    ],

];
