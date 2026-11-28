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
    'collections' => [],

];
