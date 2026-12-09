<?php

namespace App\Shared\VectorStore;

use App\Shared\DriverNotImplemented;

/**
 * Stub: selected by VECTOR_STORE=elasticsearch, fails loudly when used (ADR 0022).
 */
final class ElasticsearchVectorStore implements VectorStore
{
    public function upsert(string $collection, string $key, array $vector): void
    {
        throw DriverNotImplemented::for('the vector store', 'elasticsearch');
    }

    public function delete(string $collection, string $key): void
    {
        throw DriverNotImplemented::for('the vector store', 'elasticsearch');
    }

    public function nearest(string $collection, array $vector, int $limit, array $filter = []): array
    {
        throw DriverNotImplemented::for('the vector store', 'elasticsearch');
    }
}
