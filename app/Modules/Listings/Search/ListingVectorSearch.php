<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;
use App\Shared\Embedding\Embedder;
use App\Shared\VectorStore\VectorStore;

/**
 * Text query in, active listings out, closest first. The query is embedded by the same Embedder as the
 * listings; the store does the nearest-neighbour search and the equality filters.
 */
final class ListingVectorSearch
{
    /** Filters the store is asked to apply; anything else in $filters is ignored. */
    private const array FILTERS = ['make', 'model', 'body_type', 'transmission', 'fuel_type', 'dealer_id'];

    public function __construct(
        private readonly Embedder $embedder,
        private readonly VectorStore $vectors,
    ) {}

    /**
     * @param  array<string, string|int>  $filters  Column => value, see FILTERS.
     * @return list<ListingSearchHit>
     */
    public function search(string $query, int $limit, array $filters = []): array
    {
        $vector = $this->embedder->embed([$query])[0];

        // A query without word tokens has no direction; the store would refuse it.
        if (array_filter($vector, static fn (float $value): bool => $value !== 0.0) === []) {
            return [];
        }

        $filter = [...array_intersect_key($filters, array_flip(self::FILTERS)), 'status' => ListingStatus::Active->value];
        $matches = $this->vectors->nearest('listings', $vector, $limit, $filter);

        $listings = Listing::query()
            ->withoutEmbedding()
            ->with('dealer')
            ->whereIn('id', array_map(static fn ($match): int => (int) $match->key, $matches))
            ->get()
            ->keyBy('id');

        $hits = [];
        foreach ($matches as $match) {
            $listing = $listings->get((int) $match->key);

            // Gone between the two queries.
            if ($listing !== null) {
                $hits[] = new ListingSearchHit($listing, max(0.0, min(1.0, $match->score)));
            }
        }

        return $hits;
    }
}
