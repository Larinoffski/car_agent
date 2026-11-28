<?php

return [

    /*
    | Embedder implementation (ADR 0022): fake (deterministic, offline), openai (stub).
    */
    'provider' => env('EMBEDDING_PROVIDER', 'fake'),

    'dimensions' => (int) env('EMBEDDING_DIMENSIONS', 256),

];
