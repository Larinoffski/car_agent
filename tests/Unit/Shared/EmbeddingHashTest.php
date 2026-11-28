<?php

use App\Shared\Embedding\EmbeddingHash;

it('hashes the model string, a newline and the text with SHA-256', function () {
    expect(EmbeddingHash::of('fake-hash-v1', 'some text'))->toBe(hash('sha256', "fake-hash-v1\nsome text"));
});

it('differs when the text or the model differs', function () {
    $base = EmbeddingHash::of('m1', 'text');

    expect(EmbeddingHash::of('m1', 'text!'))->not->toBe($base)
        ->and(EmbeddingHash::of('m2', 'text'))->not->toBe($base)
        ->and($base)->toHaveLength(64);
});
