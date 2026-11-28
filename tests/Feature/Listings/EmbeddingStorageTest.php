<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('adds the embedding columns to listings', function () {
    expect(Schema::hasColumns('listings', ['embedding', 'embedding_model', 'embedding_hash', 'embedded_at']))->toBeTrue();

    $type = DB::selectOne(
        "SELECT format_type(a.atttypid, a.atttypmod) AS type FROM pg_attribute a WHERE a.attrelid = 'listings'::regclass AND a.attname = 'embedding'"
    );

    expect($type->type)->toBe('vector('.config('embedding.dimensions').')');
});

it('indexes the embedding with HNSW over cosine distance, using the configured build parameters', function () {
    $index = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE tablename = 'listings' AND indexname = 'listings_embedding_hnsw'");

    expect($index)->not->toBeNull()
        ->and($index->indexdef)->toContain('USING hnsw')
        ->and($index->indexdef)->toContain('vector_cosine_ops')
        ->and($index->indexdef)->toContain('m=\''.config('vector.pgvector.hnsw.m').'\'')
        ->and($index->indexdef)->toContain('ef_construction=\''.config('vector.pgvector.hnsw.ef_construction').'\'');
});

it('maps the listings collection to the embedding column', function () {
    expect(config('vector.collections.listings'))->toBe(['table' => 'listings', 'key' => 'id', 'column' => 'embedding']);
});
