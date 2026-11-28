<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Enums\SearchMode;

/**
 * The one entry point for searching listings by text: picks the implementation for the mode. The HTTP endpoint,
 * the retrieval evaluation and later the agent tools all call it.
 */
final class ListingSearch
{
    public function __construct(
        private readonly ListingFullTextSearch $fullText,
        private readonly ListingVectorSearch $vector,
        private readonly ListingHybridSearch $hybrid,
    ) {}

    /**
     * @param  array<string, string|int>  $filters  Column => value, see ListingSearchFilters.
     * @return list<ListingSearchHit> Scores mean different things per mode and are comparable within one result only.
     */
    public function search(SearchMode $mode, string $query, int $limit, array $filters = []): array
    {
        return match ($mode) {
            SearchMode::Fulltext => $this->fullText->search($query, $limit, $filters),
            SearchMode::Vector => $this->vector->search($query, $limit, $filters),
            SearchMode::Hybrid => $this->hybrid->search($query, $limit, $filters),
        };
    }
}
