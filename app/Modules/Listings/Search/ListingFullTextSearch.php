<?php

namespace App\Modules\Listings\Search;

use App\Shared\Search\PostgresRankedSearch;

/**
 * Text query in, active listings out, best text match first: PostgreSQL full-text search over
 * listings.search_vector, ranked by ts_rank (which honours the weights of the column), the same equality
 * filters as the vector search, and the listing id as the tie-break.
 */
final class ListingFullTextSearch
{
    public function __construct(
        private readonly PostgresRankedSearch $ranked,
        private readonly ListingHitLoader $hits,
    ) {}

    /**
     * @param  array<string, string|int>  $filters  Column => value, see ListingSearchFilters.
     * @return list<ListingSearchHit> Scored by ts_rank: a positive number, not bounded by 1.
     */
    public function search(string $query, int $limit, array $filters = []): array
    {
        [$where, $bindings] = ListingSearchFilters::sql(ListingSearchFilters::forActiveListings($filters));

        return $this->hits->load($this->ranked->fullText(ListingSearchFilters::source(), $query, $limit, $where, $bindings));
    }
}
