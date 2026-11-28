<?php

namespace App\Modules\Listings\Search;

use App\Shared\Search\PostgresRankedSearch;

/**
 * Hybrid search over active listings (ADR 0045): a full-text list and a vector list, each the top `candidates`
 * listings that pass the filters, fused with Reciprocal Rank Fusion by PostgresRankedSearch in one statement.
 * The statement, its fallbacks for a query without terms or without a vector, and its refusal to run under another
 * vector store than pgvector are described there.
 */
final class ListingHybridSearch
{
    public function __construct(
        private readonly PostgresRankedSearch $ranked,
        private readonly ListingHitLoader $hits,
    ) {}

    /**
     * @param  array<string, string|int>  $filters  Column => value, see ListingSearchFilters.
     * @return list<ListingSearchHit> Scored by RRF: at most 2 / (k + 1), far below 1.
     */
    public function search(string $query, int $limit, array $filters = []): array
    {
        [$where, $bindings] = ListingSearchFilters::sql(ListingSearchFilters::forActiveListings($filters));

        return $this->hits->load($this->ranked->hybrid(ListingSearchFilters::source(), $query, $limit, $where, $bindings));
    }
}
