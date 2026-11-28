<?php

namespace App\Modules\Listings\Search;

use Illuminate\Database\ConnectionInterface;

/**
 * Text query in, active listings out, best text match first: PostgreSQL full-text search over
 * listings.search_vector, ranked by ts_rank (which honours the weights of the column), the same equality
 * filters as the vector search, and the listing id as the tie-break.
 */
final class ListingFullTextSearch
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly FullTextQuery $query,
        private readonly ListingHitLoader $hits,
    ) {}

    /**
     * @param  array<string, string|int>  $filters  Column => value, see ListingSearchFilters.
     * @return list<ListingSearchHit> Scored by ts_rank: a positive number, not bounded by 1.
     */
    public function search(string $query, int $limit, array $filters = []): array
    {
        [$where, $filterBindings] = ListingSearchFilters::sql(ListingSearchFilters::forActiveListings($filters));

        // A query with no searchable terms is an empty tsquery, which matches nothing.
        $rows = $this->db->select(
            'WITH q AS (SELECT '.$this->query->sql().' AS query) '
            .'SELECT id, ts_rank(search_vector, q.query) AS score FROM listings, q '
            ."WHERE search_vector @@ q.query{$where} ORDER BY score DESC, id LIMIT ?",
            [...$this->query->bindings($query), ...$filterBindings, $limit],
        );

        $scores = [];
        foreach ($rows as $row) {
            /** @var object{id: int, score: float|string} $row */
            $scores[(int) $row->id] = (float) $row->score;
        }

        return $this->hits->load($scores);
    }
}
