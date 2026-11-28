<?php

namespace App\Shared\Embedding;

use App\Shared\DriverNotImplemented;

/**
 * Stub: selected by EMBEDDING_PROVIDER=openai, fails loudly when used (ADR 0022).
 */
final class OpenAiEmbedder implements Embedder
{
    public function embed(array $texts): array
    {
        throw DriverNotImplemented::for('the embedder', 'openai');
    }

    public function dimensions(): int
    {
        throw DriverNotImplemented::for('the embedder', 'openai');
    }

    public function model(): string
    {
        throw DriverNotImplemented::for('the embedder', 'openai');
    }
}
