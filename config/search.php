<?php

return [

    /*
    | Full-text search over listings (PostgreSQL tsvector, ADR 0046).
    |
    | 'config' is the text search configuration the queries parse with. It must name the configuration that
    | listings.search_vector was generated with, which the migration fixes ('english'); a test compares the two.
    | Changing it needs a migration that recreates the column and its GIN index.
    |
    | 'parser' turns the query text into a tsquery: 'websearch' (websearch_to_tsquery: AND, with quotes, "or"
    | and "-") or 'or' (the terms of plainto_tsquery joined with OR, kept as an alternative for the evaluation).
    | The choice and its measurements are in docs/retrieval-eval.md.
    */
    'fulltext' => [
        'config' => 'english',
        'parser' => env('SEARCH_FULLTEXT_PARSER', 'websearch'),
    ],

    /*
    | Hybrid search (ADR 0045): a full-text list and a vector list, each cut to 'candidates' rows, fused with
    | Reciprocal Rank Fusion score = sum of 1 / (rrf_k + rank). The values are chosen in docs/retrieval-eval.md.
    |
    | The vector list cannot be longer than the index scan is. With vector.pgvector.iterative_scan = off a scan
    | returns at most hnsw.ef_search (vector.pgvector.ef_search, 40) rows, so 'candidates' above it only lengthens
    | the full-text list. The default iterative scan (relaxed_order) keeps scanning until the list is full.
    */
    'hybrid' => [
        'candidates' => (int) env('SEARCH_HYBRID_CANDIDATES', 100),
        'rrf_k' => (int) env('SEARCH_HYBRID_RRF_K', 60),
    ],

];
