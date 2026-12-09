<?php

namespace App\Modules\Listings\Retrieval;

use App\Modules\Listings\Search\ListingSearchFilters;
use Illuminate\Database\ConnectionInterface;

/**
 * Resolves a golden query's relevance rule to listing ids: the active listings that pass the request filters
 * and satisfy every rule. Searches only ever return active listings, so a sold one can never be relevant.
 */
final class RelevantListings
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return list<int> Sorted by id. */
    public function ids(GoldenQuery $query): array
    {
        [$sql, $bindings] = ListingSearchFilters::sql(ListingSearchFilters::forActiveListings($query->filters));

        foreach ($query->rules as $rule) {
            [$condition, $ruleBindings] = $rule->sql();
            $sql .= " AND {$condition}";
            $bindings = [...$bindings, ...$ruleBindings];
        }

        $ids = [];
        foreach ($this->db->select('SELECT id FROM listings WHERE true'.$sql.' ORDER BY id', $bindings) as $row) {
            /** @var object{id: int} $row */
            $ids[] = (int) $row->id;
        }

        return $ids;
    }
}
