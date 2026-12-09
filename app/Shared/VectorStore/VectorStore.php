<?php

namespace App\Shared\VectorStore;

interface VectorStore
{
    /**
     * @param  list<float>  $vector
     */
    public function upsert(string $collection, string $key, array $vector): void;

    public function delete(string $collection, string $key): void;

    /**
     * Nearest neighbours by cosine similarity, closest first.
     *
     * @param  list<float>  $vector
     * @param  array<string, scalar>  $filter  Column => value equality, all conditions must hold.
     * @return list<VectorMatch>
     */
    public function nearest(string $collection, array $vector, int $limit, array $filter = []): array;
}
