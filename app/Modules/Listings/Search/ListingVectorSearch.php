<?php

namespace App\Modules\Listings\Search;

use App\Shared\Embedding\Embedder;
use App\Shared\VectorStore\VectorStore;

/**
 * Text query in, active listings out, closest first. The query is embedded by the same Embedder as the
 * listings; the store does the nearest-neighbour search and the equality filters.
 */
final class ListingVectorSearch
{
    public function __construct(
        private readonly Embedder $embedder,
        private readonly VectorStore $vectors,
        private readonly ListingHitLoader $hits,
    ) {}

    /**
     * @param  array<string, string|int>  $filters  Column => value, see ListingSearchFilters.
     * @return list<ListingSearchHit>
     */
    public function search(string $query, int $limit, array $filters = []): array
    {
        $vector = $this->embedder->embed([$query])[0];

        // A query without word tokens has no direction; the store would refuse it.
        if (array_filter($vector, static fn (float $value): bool => $value !== 0.0) === []) {
            return [];
        }

        $matches = $this->vectors->nearest('listings', $vector, $limit, ListingSearchFilters::forActiveListings($filters));

        $scores = [];
        foreach ($matches as $match) {
            $scores[(int) $match->key] = max(0.0, min(1.0, $match->score));
        }

        return $this->hits->load($scores);
    }
}
