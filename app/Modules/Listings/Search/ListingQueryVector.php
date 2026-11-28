<?php

namespace App\Modules\Listings\Search;

use App\Shared\Embedding\Embedder;

/**
 * Embeds the text of a search query. A text without word tokens has no direction: the embedder gives it a zero
 * vector, which no vector store can search with, so there is no vector for it.
 */
final class ListingQueryVector
{
    public function __construct(private readonly Embedder $embedder) {}

    /** @return list<float>|null */
    public function of(string $query): ?array
    {
        $vector = $this->embedder->embed([$query])[0];

        return array_filter($vector, static fn (float $value): bool => $value !== 0.0) === [] ? null : $vector;
    }
}
