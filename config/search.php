<?php

return [

    /*
    | Full-text search over listings (PostgreSQL tsvector, ADR 0046).
    |
    | 'config' is the text search configuration. The generated column listings.search_vector is built with it
    | when the migration runs, and queries are parsed with it, so it is one value in one place. Changing it
    | needs a migration that recreates the column and its GIN index.
    |
    | 'parser' turns the query text into a tsquery: 'websearch' (websearch_to_tsquery: AND, with quotes, "or"
    | and "-"), 'plain' (plainto_tsquery: AND) or 'or' (the terms of plainto_tsquery joined with OR). The
    | choice and its measurements are in docs/retrieval-eval.md.
    */
    'fulltext' => [
        'config' => 'english',
        'parser' => env('SEARCH_FULLTEXT_PARSER', 'websearch'),
    ],

    /*
    | Hybrid search (ADR 0045): a full-text list and a vector list, each cut to 'candidates' rows, fused with
    | Reciprocal Rank Fusion score = sum of 1 / (rrf_k + rank). The values are chosen in docs/retrieval-eval.md.
    */
    'hybrid' => [
        'candidates' => (int) env('SEARCH_HYBRID_CANDIDATES', 100),
        'rrf_k' => (int) env('SEARCH_HYBRID_RRF_K', 60),
    ],

];
