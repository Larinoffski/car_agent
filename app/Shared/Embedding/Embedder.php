<?php

namespace App\Shared\Embedding;

interface Embedder
{
    /**
     * @param  list<string>  $texts
     * @return list<list<float>> One vector per text, in order.
     */
    public function embed(array $texts): array;

    public function dimensions(): int;

    /**
     * Version string of the embedding model, e.g. "fake-hash-v1"; stored next to vectors to detect stale ones.
     */
    public function model(): string;
}
